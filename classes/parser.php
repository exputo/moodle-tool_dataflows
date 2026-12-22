<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace tool_dataflows;

use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\Token;
use Symfony\Component\ExpressionLanguage\TokenStream;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use tool_dataflows\local\provider\expression_provider;

/**
 * Expression Parsing helper class
 *
 * @package    tool_dataflows
 * @author     Kevin Pham <kevinpham@catalyst-au.net>
 * @copyright  Catalyst IT, 2022
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class parser {
    /** @var parser Signelton instance. */
    private static $instance = null;

    /** @var ExpressionLanguage Language parser/evaluator. */
    private $expressionlanguage;

    /**
     * Gets the parser instance.
     *
     * @return parser
     */
    public static function get_parser(): parser {
        if (is_null(self::$instance)) {
            self::$instance = new parser();
        }
        return self::$instance;
    }

    /** @var Lexer A local copy of the lexer to use in variable name discovery. */
    private $lexer = null;

    /**
     * Constructor for the parser
     *
     * Sets an expression language object and registers any supported methods.
     */
    private function __construct() {
        global $CFG;
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            $cache = new ApcuAdapter();
        } else {
            $cache = new FilesystemAdapter('dataflows', 0, $CFG->cachedir);
        }
        $expressionlanguage = new ExpressionLanguage($cache, [new expression_provider()]);

        $this->expressionlanguage = $expressionlanguage;
    }

    /**
     * Gets the lexer.
     *
     * @return Lexer
     */
    private function get_lexer(): Lexer {
        if (is_null($this->lexer)) {
            $this->lexer = new Lexer();
        }
        return $this->lexer;
    }

    /**
     * Find all the variables referenced within this string.
     * We assume that the expressions are all valid.
     *
     * @param string $string
     * @return array
     */
    public function find_variable_names(string $string): array {
        [$hasexpression, $matches] = $this->has_expression($string);
        if (!$hasexpression) {
            return [];
        }

        $vars = [];
        foreach ($matches as $match) {
            $vars = array_merge($vars, $this->get_names_from_tokens($match['expression']));
        }
        return $vars;
    }

    /**
     * Get all variables names referenced in a single expression.
     *
     * @param string $expression
     * @return array
     */
    private function get_names_from_tokens(string $expression): array {
        $stream = $this->get_lexer()->tokenize($expression);

        // We use $prevdot to avoid extracting 'dangling' variables E.g. 'c' would not be extracted from 'a[b].c'.
        // These values would not be retrieved from the variable store.
        $prevdot = false;

        $names = [];
        while (!$stream->isEOF()) {
            $token = $stream->current;
            if (!$prevdot && $token->test(Token::NAME_TYPE)) {
                $name = $this->get_name_from_tokens($stream);
                if ($name !== false) {
                    // Names can come back with a dangling dot; linting expressions would prevent it.
                    // TODO: https://github.com/exputo/moodle-tool_dataflows/issues/1.
                    $names[] = rtrim($name, '.');
                }
            } else {
                $prevdot = ($stream->current->value === '.');
                $stream->next();
            }
        }
        return array_unique($names);
    }

    /**
     * Extracts a single variable name from the token stream. It Does not extract function names.
     *
     * @param TokenStream $stream
     * @return string|false
     */
    private function get_name_from_tokens(TokenStream $stream) {
        // A name is a sequence of name tokens separated by dots. We don't want functions.
        // We make the assumption here that we will not be storing functions inside variables.
        $name = '';
        while ($stream->current->test(Token::NAME_TYPE)) {
            $name .= $stream->current->value;
            $stream->next();
            if ($stream->current->value !== '.') {
                break;
            }

            $name .= '.';
            $stream->next();
        }

        if ($stream->current->value === '(') {
            // False alarm. We don't want function names.
            return false;
        }
        return $name;
    }

    /**
     * Loops through the properties of the input yaml and returns a parsed object back
     *
     * @param   \stdClass $yaml
     * @param   array $variables
     * @return  \stdClass $yaml
     */
    public function evaluate_recursive($yaml, $variables) {
        $resolvedvalues = new \stdClass();
        $unresolvedvalues = new \stdClass();
        foreach ($yaml as $key => &$string) {
            // If the field was NULL, then it should be skipped.
            if (is_null($string)) {
                continue;
            }

            // If the field is a nested object, recurse and continue evalulating.
            if (is_object($string) || is_array($string)) {
                $string = $this->evaluate_recursive($string, $variables);
                continue;
            }

            [$hasexpression] = $this->has_expression($string);
            if (!$hasexpression) {
                $resolvedvalues->{$key} = $string;
            } else {
                $unresolvedvalues->{$key} = $string;
            }
        }
        $max = 1;
        while ($max) {
            $max--;
            foreach ($unresolvedvalues as $key => &$string) {
                [$hasexpression] = $this->has_expression($string);
                if ($hasexpression) {
                    $resolved = $this->evaluate($string, $variables);
                    if ($resolved !== $string) {
                        if (is_array($yaml)) {
                            $yaml = (object) $yaml;
                        }
                        $yaml->{$key} = $resolved;
                        $resolvedvalues->{$key} = $resolved;
                        $max++;

                        // The result is data: never evaluate it again, even if it contains an expression.
                        unset($unresolvedvalues->{$key});
                    }
                }
            }
        }

        return $yaml;
    }

    /**
     * Given an expression, and data. Evaluate and return the result.
     *
     * @param   string $expression
     * @param   array $variables containing anything relevant to the evaluation of the result
     * @return  mixed
     */
    public function evaluate(string $expression, array $variables) {
        return $this->internal_evaluator($expression, $variables, function () {
            // Do nothing.
        });
    }

    /**
     * Evalulates the expression provided and on fail will throw an exception.
     *
     * @param   string         $expression
     * @param   array          $variables containing anything relevant to the evaluation of the result
     * @param   callable|null  $failcallback containing anything relevant to the evaluation of the result
     * @return  mixed
     */
    public function evaluate_or_fail(string $expression, array $variables, ?callable $failcallback = null) {
        return $this->internal_evaluator($expression, $variables, $failcallback);
    }

    /**
     * Returns whether or not the provided string contains an expression, and the matches
     *
     * @param   string $expression the raw string being checked - might contain an expression
     * @return  array $matches
     */
    public function has_expression(string $expression): array {
        preg_match_all('/(?<expressionwrapper>\${{(?<expression>.*)}})/mU', (string) $expression, $matches, PREG_SET_ORDER);
        return [!empty($matches), $matches];
    }

    /**
     * Evaluate a single expression, treating a missing key or property as null.
     *
     * @param   string $expression the expression, without the ${{ }} wrapper
     * @param   array $variables containing anything relevant to the evaluation of the result
     * @return  mixed
     */
    private function evaluate_quietly(string $expression, array $variables) {
        // A missing key or property is how expressions test for optional data, e.g. isset(a["b"]),
        // so it evaluates to null without a warning. Every other error is passed on.
        set_error_handler(function (int $errno, string $errstr): bool {
            return ($errno & (E_WARNING | E_NOTICE))
                && preg_match('/^(Undefined (array key|index|offset|property)|Trying to access array offset)/', $errstr);
        });
        try {
            return $this->expressionlanguage->evaluate($expression, $variables);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Evalulates the expressions in the string provided.
     *
     * @param   string $string
     * @param   array $variables containing anything relevant to the evaluation of the result
     * @param   callable|null $failcallback containing anything relevant to the evaluation of the result
     * @return  mixed
     */
    private function internal_evaluator(string $string, array $variables, ?callable $failcallback) {
        // Lint expressions when a step is saved.
        // TODO: https://github.com/exputo/moodle-tool_dataflows/issues/1.
        $evaluatedexpression = $string;
        [$hasexpression, $matches] = $this->has_expression($string);
        if ($hasexpression) {
            $replacements = [];
            foreach ($matches as $match) {
                // Try and evalulate the expression. For results that could
                // not be matched, log this since it's probably defined in
                // the wrong spot.
                try {
                    $parsethis = trim($match['expression']);
                    $result = $this->evaluate_quietly($parsethis, $variables);
                    if ($result === null) {
                        if ($failcallback) {
                            $failcallback('Could not evaluate the expression ${{ ' . $parsethis . ' }}');
                        } else {
                            throw new \Exception('Could not evaluate the expression ${{ ' . $parsethis . ' }}');
                        }
                    }
                    // Set the evalulated expression to the one that passed through the expression language.
                    if (isset($result)) {
                        if (!is_object($result) && $match['expressionwrapper'] !== $string) {
                            // The expression is only part of the string: its result replaces it in the text.
                            // All replacements are made at once, after the loop, so text that one result
                            // brings in is never matched against the next expression.
                            $replacements[$match['expressionwrapper']] = (string) $result;
                        } else if (count($matches) === 1) {
                            // Number of expressions in this string is one, so we can safely return the result of the evaluation.
                            $evaluatedexpression = $result;
                        }
                    }
                } catch (\Throwable $e) {
                    if (isset($failcallback)) {
                        $failcallback("{$e->getMessage()}. for expression $string", $e);
                    } else {
                        throw $e;
                    }
                    continue;
                }
            }
            if ($replacements && is_string($evaluatedexpression)) {
                $evaluatedexpression = strtr($evaluatedexpression, $replacements);
            }

            return $evaluatedexpression;
        }
        return $string;
    }

    /**
     * Returns whether or not the string content provided is valid YAML
     *
     * Note that this method assumes a flat string value (which is valid by
     * default) is invalid. Instead it must parse and represent some structured
     * content.
     *
     * @param   string $contents
     * @return  true|string True if the contents is valid yaml, or an error as a string if not
     */
    public static function validate_yaml(string $contents) {
        $invalidyaml = false;
        try {
            $yaml = Yaml::parse($contents, Yaml::PARSE_OBJECT_FOR_MAP);
            if (isset($yaml) && gettype($yaml) !== 'object') {
                $invalidyaml = true;
            }
        } catch (ParseException $e) {
            $invalidyaml = true;
        }

        if ($invalidyaml) {
            return new \lang_string('invalidyaml', 'tool_dataflows');
        }

        // Contents is valid YAML contents.
        return true;
    }
}
