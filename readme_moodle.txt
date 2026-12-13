Updating the bundled libraries
==============================

The libraries in vendor/ are managed with Composer and committed. composer.json pins the
platform to the plugin's lowest supported PHP (8.1), so the resolved versions work on every
supported PHP whatever PHP runs Composer.

Symfony stays on the 6.4 LTS line (security fixes until November 2027) while the plugin
supports PHP 8.1. Symfony 7.4 LTS needs PHP 8.2: moving to it means raising the plugin's
PHP minimum (composer.json platform and require, environment.xml, the CI matrix and the
README) in the same release.

To update them, from the plugin directory:

    composer update --no-dev --prefer-dist --no-plugins --no-scripts
    composer audit

To add a library:

    composer require --no-plugins --no-scripts vendor/package:^1.2

Then:

1. Remove anything in vendor/ that is not needed at run time (tests, docs, bin scripts),
   as earlier updates did, and check nothing core already ships is bundled twice.
2. Update thirdpartylibs.xml: one entry per package, with its version and licence.
3. Run the PHPUnit suite and moodle-plugin-ci against the lowest and highest supported Moodle.
4. Commit composer.json, composer.lock, vendor/ and thirdpartylibs.xml together.

The bundled autoloader is not loaded on every request. tool_dataflows\local\vendor_loader loads
it the first time a bundled class is needed, appended after core's autoloader, so where core
ships the same library core's copy is used.

Where core ships a library, its version is the one that runs. Moodle 5.3 core, for example,
ships monolog/monolog 3.9, psr/log and symfony/deprecation-contracts and service-contracts on
every site, so the bundled copies of those are not used there. A site installed with core's
Composer dev dependencies (developer and CI sites) also loads core's symfony/yaml and
symfony/var-exporter 7.4 instead of the bundled 6.4. Code here must work with both versions
of any library core ships; check core's composer.lock on each supported branch when updating.

See https://moodledev.io/docs/apis/commonfiles/thirdpartylibs.xml
