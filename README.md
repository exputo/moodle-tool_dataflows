# Dataflows for Moodle

Dataflows is a workflow and ETL engine for Moodle. A dataflow is a graph of steps that reads data (CSV, JSON, SQL, Moodle events), transforms, filters and branches on it, and writes it to files, the database, SFTP, S3, Azure Data Lake or web services. Dataflows run on a schedule, from a Moodle event, from a web service call, or by hand. Step settings can use [expressions](./VARIABLES.md) written as `${{ ... }}`. See [recipes/](./recipes) for examples to import.

Originally developed by Catalyst IT, with support from University College London and the NSW Department of Education. Currently maintained by Exputo.

## Requirements

Moodle 4.5, 5.1, 5.2 or 5.3, on the PHP versions each supports. The `MOODLE_405_STABLE` branch covers all of them. Totara is not supported.

Optional programs: graphviz (diagrams), gzip and gpg (their steps). Each one's path is set in the plugin settings, and steps that need one say so when it is missing. On Windows servers, file steps can only use relative paths.

## Installation

Install it as `admin/tool/dataflows` like any Moodle plugin. The libraries it needs are bundled.

## Configuration

Site administration > Plugins > Admin tools > Dataflows:

- **Enable automatic runs**: scheduled, event and web service runs only happen while this is on.
- **Permitted directories**: the local directories steps may use, apart from each run's scratch directory. Empty by default.
- **Step limits**: emails per run, wait time, memory, and whether web service and AWS steps may use admin accounts or server credentials.

## Security

A dataflow can read and change anything in Moodle and send data elsewhere, so only site administrators can edit dataflows. Step secrets are encrypted with the site's encryption key and never exported.

Report security problems through a [private security advisory](https://github.com/exputo/moodle-tool_dataflows/security/advisories/new), not a public issue. Bugs and feature requests go in [issues](https://github.com/exputo/moodle-tool_dataflows/issues).

## Upgrading from a Catalyst IT release

5.0.0 fixes security issues in earlier releases. Existing dataflows keep running, but:

- Only site administrators can open the dataflows pages. Managers lose access.
- "Enable automatic runs" now takes effect. The upgrade turns it on if you have enabled dataflows.
- Event triggers set to "immediately" now queue the run.
- Review the new step limits afterwards. The upgrade relaxes them where existing steps need it.
- Secrets are tied to the site's encryption key. There is no downgrade.

## Developers

[Creating a new step type](./NEW_STEP.md) · [Variables](./VARIABLES.md) · [Updating bundled libraries](./readme_moodle.txt)
