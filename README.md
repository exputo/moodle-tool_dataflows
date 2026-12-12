# moodle-tool_dataflows

<a href="https://github.com/exputo/moodle-tool_dataflows/actions">
<img src="https://github.com/exputo/moodle-tool_dataflows/actions/workflows/moodle-plugin-ci.yml/badge.svg">
</a>

- [What is this?](#what-is-this)
- [Supported versions](#supported-versions)
- [Installation](#installation)
  - [Dependencies](#dependencies)
- [Configuration](#configuration)
- [Security](#security)
- [Concepts](#concepts)
- [Guides](#guides)
- [Issues](#issues)
- [Credits](#credits)

## What is this?

Dataflows is a generic workflow and processing engine. A dataflow is a graph of steps: read a CSV,
JSON file, SQL query or Moodle event; transform, filter and branch on the records; and write them to
files, the database, remote storage (SFTP, S3, Azure Data Lake) or web services. Dataflows run on a
schedule, from a Moodle event, from a web service, or by hand.

## Supported versions

| Moodle  | PHP       |
|---------|-----------|
| 4.5     | 8.1 - 8.3 |
| 5.1     | 8.2 - 8.4 |
| 5.2     | 8.3 - 8.4 |
| 5.3     | 8.3 - 8.4 |

The `MOODLE_405_STABLE` branch supports all of them. Older Moodle versions and Totara are not
supported.

The plugin is developed and tested on Linux. On a Windows server, local file paths that use `\`
or a drive letter are refused, which includes `[dataroot]` paths, so file steps can only use
relative paths there.

## Installation

From the Moodle code directory (`public/` from Moodle 5.1):

```
git clone git@github.com:exputo/moodle-tool_dataflows.git admin/tool/dataflows
```

Then visit Site administration > Notifications to install it. The libraries the plugin needs are
bundled in `vendor/`; there is no `composer install` step.

### Dependencies

Some steps and pages need programs on the server. Each is optional: what needs it says so when it
is missing.

| Program  | Used for                                   | Setting                                      |
|----------|--------------------------------------------|----------------------------------------------|
| graphviz | Drawing the dataflow diagrams              | Site administration > Server > System paths, "Path to dot" |
| gzip     | The compression steps                      | Dataflows settings, "Path to gzip executable" |
| gpg      | The GPG steps                              | Dataflows settings, "Path to GPG executable" and "Path to keyring directory" |

On Debian or Ubuntu:

```
apt install graphviz gzip gnupg
```

The S3 and SNS steps use the AWS SDK that ships with Moodle.

## Configuration

Site administration > Plugins > Admin tools > Dataflows. Before any dataflow runs:

- **Enable automatic runs**: scheduled, event and web service runs only happen while this is on.
- **Permitted directories**: the only local directories steps may read and write, apart from each
  run's own scratch directory. Empty by default.
- **Step limits**: the most emails a run may send, the longest a wait step may wait, the most data a
  step may hold in memory, whether web service steps may run as a site administrator, and whether
  S3/SNS steps may use the server's own AWS credentials.

## Security

A dataflow can read and change anything in the Moodle database and in the permitted directories,
and can send data to other servers. Treat the right to edit dataflows as equal to site
administration:

- Editing dataflows and steps needs `moodle/site:config` as well as `tool/dataflows:managedataflows`.
- None of the plugin's capabilities are given to any role by default. A check on Site
  administration > Reports > Security checks lists any role they have been granted to.
- Step secrets (passwords, keys, tokens) are encrypted in the database with Moodle's encryption
  key, and replaced with a placeholder in exports and in the run's variables.

## Concepts

1. A dataflow is a collection of steps that are linked into a graph of the execution order.
2. There are three classes of step: trigger, connector and flow.
3. A dataflow has at most one trigger step, which starts it: a cron schedule, a Moodle event or a
   web service call. A dataflow with no trigger can only be run by hand.
4. A connector step runs once, for example to copy a file from A to B.
5. A flow step runs once for each record in a stream of data, for example a curl call for every
   row of a CSV file. Reader steps (CSV, JSON, SQL) start a flow.
6. Steps can branch: some have several outputs, like a unix `tee`, and some choose an output by a
   condition, like a `case` statement.
7. Each step exposes variables in its own namespace. Step settings can use them in
   [Symfony expressions](https://symfony.com/doc/current/reference/formats/expression_language.html),
   written as `${{ ... }}`. Each step lists the variables it exposes. See
   [VARIABLES.md](./VARIABLES.md).
8. A dataflow can be saved while it is invalid, to ease authoring, but cannot run until it is valid.
9. Dataflows can be enabled and disabled, exported and imported as YAML, and dry run, which runs
   the steps without their side effects. See [recipes/](./recipes) for examples to import.

## Guides

- [Creating a new step type](./NEW_STEP.md)
- [Variables](./VARIABLES.md)
- [Updating the bundled libraries](./readme_moodle.txt)

## Issues

Report bugs and feature requests on
[GitHub](https://github.com/exputo/moodle-tool_dataflows/issues).

Please do not report security problems in public issues. Use
[a private security advisory](https://github.com/exputo/moodle-tool_dataflows/security/advisories/new)
instead.

## Credits

Dataflows was created by [Catalyst IT Australia](https://www.catalyst-au.net/), with the support
of University College London and the NSW Department of Education (who sponsored the event trigger).
It is now maintained by Exputo.
