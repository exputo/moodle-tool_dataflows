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

5.0.0 fixes security issues in earlier releases and keeps existing dataflows working where it safely can. After upgrading, open Site administration > Reports > System status: **Dataflows to review after the upgrade to 5.0.0** lists each dataflow that will not run, or will run differently, and what to change. The upgrade prints the same list.

What the upgrade keeps working for you:

- **Automatic runs**: "Enable automatic runs" now takes effect. The upgrade turns it on if any dataflow is enabled. While it is off, events are not queued.
- **Run immediately**: still runs the dataflow in the request that fired the event, once its changes are saved, when all its steps stay inside Moodle's database (filters, transformers, logic, variables, logging and user updates). A dataflow with any other step is queued and runs in the background, usually within a minute; the review list names those.
- **Web service trigger**: it now needs the capability `tool/dataflows:triggerdataflow`. The upgrade gives accounts that already had tokens for it a role with that capability, "Dataflow web service callers", and authorises them on the Dataflow service.
- **Step limits** (emails per run, wait time, memory, admin and server-credential use): the upgrade relaxes each one where existing steps need it. Review them afterwards.
- **Logging**: dataflows that logged at DEBUG now log at INFO; the upgrade names them.
- **Run history** is kept (new sites keep 90 days).

What changes, and what to do:

- **Access**: only site administrators can open the dataflows pages. Managers lose access.
- **Secrets**: they are encrypted with the site's encryption key. There is no downgrade. On a copy of the database with another key, steps say which secret to enter again. Exports never include them; curl headers export with their names and the values of plain headers such as Content-Type, and an imported flow asks for the others.
- **Update user step**: it may set name, contact, institution, locale, display and mail preferences, `suspended`, and custom profile fields. `auth` and `password` are left out, as before. Other fields (`username`, `deleted`...) are refused. Site administrators, guest and deleted users are skipped with a warning. The step now fires `user_updated` after saving, so cohort rules and other plugins see the change; it does not start other dataflows.
- **Expressions** are evaluated once. Data a dataflow reads (records, event data, files, query results) is never evaluated as an expression, and a dataflow variable whose value contains `${{` is not saved. A filter, switch or find condition that cannot be evaluated is false, with a warning; earlier releases treated it as true.
- **SQL**: values in optional `[[ ]]` fragments are bound, not pasted into the SQL, so they can be compared or matched (`= '${{ x }}'`, `LIKE '%${{ x }}'`) but not used as a column name, list or LIMIT. `count` is the number of rows. Whether a query reads or writes is decided by its first keyword.
- **Paths**: local paths must be relative (inside the run's folder) or inside a permitted directory, with no `..`, and links are followed before checking. Stream and URL paths (`php://output`, `https://` in a file reader) are refused. A curl destination starting with `/` is now an absolute path.
- **Other steps**: an invalid regex pattern stops the run; directory listing patterns cannot contain `/`; a run reads at most 1,000 queued events, the rest the next minute; deleting a dataflow deletes its runs and queued events.
- **Libraries**: the plugin bundles fewer libraries and loads them only when a dataflow needs them. Code in other plugins that relied on its Symfony or Monolog classes must bring its own.

## Developers

[Creating a new step type](./NEW_STEP.md) · [Variables](./VARIABLES.md) · [Updating bundled libraries](./readme_moodle.txt)
