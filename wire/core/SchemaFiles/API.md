# SchemaFiles

Schema files keep the definition of each field and template as a file in `/site/schema/`, 
so that schema can be kept in version control and deployed with the site's code. 

**Experimental (since 3.0.279):** the feature is usable, though the file format, settings 
and commands may still change between versions. Try it on a copy of a site first.

The database remains what ProcessWire reads at runtime. The files say what the schema is 
meant to be, and nothing changes in the database until the files are applied.

- **export** writes fields and templates from the database to files.
- **apply** makes the database match the files.
- **status** and **diff** compare the two without changing anything.

There are three ways to use it: the `php index.php schema` commands, the Schema Files 
screen in the admin (the `ProcessSchemaFiles` module), and the `SchemaFiles` class from PHP.

## Enabling

Add the setting to `/site/config.php`. The feature is off unless `enabled` is true.

```php
// where fields and templates are edited
$config->schemaFiles = [ 'enabled' => true, 'mode' => 'dev' ];

// where the files are deployed to and applied
$config->schemaFiles = [ 'enabled' => true, 'mode' => 'live' ];
```

| Setting      | Type   | Default  | Description                                                                 |
|--------------|--------|----------|-----------------------------------------------------------------------------|
| `enabled`    | bool   | `false`  | Enable schema files?                                                        |
| `mode`       | string | `'live'` | `'dev'` or `'live'`, see below. Any other value is `'live'`.                |
| `path`       | string | `''`     | Directory for the files, or blank for `/site/schema/`.                      |
| `fieldtypes` | array  | `[]`     | Class names of Fieldtypes to include that have not declared support.        |

The array in `/site/config.php` replaces the default one, and a setting it does not have 
takes its default value.

### Dev and live mode

The mode is the one setting that differs between copies of the same site.

- **`dev`:** this installation is an author of the schema. A field or template saved, 
  renamed or deleted in the admin (or by the API) updates its file at once, for you to 
  commit and deploy.
- **`live`:** the files are only read. A field or template changed here is reported as 
  `drift`, and apply leaves it alone until you decide what to do about it.

Use `dev` where fields and templates are edited, and `live` everywhere the files are 
deployed to, which includes a staging site. A live site in dev mode would write a change 
made there to its file, the next deployment would overwrite that file, and apply would 
then replace the change without reporting it.

A boolean `writeBack` setting overrides whether files are written, for an installation 
that needs this to differ from its mode. A setting with `'writeBack' => true` and no 
`mode` (the 3.0.279 form) is treated as dev mode.

## Workflow

### First time

On the dev site, enable the feature in `dev` mode and write the files:

```
php index.php schema export --all
```

Commit `/site/schema/`. Exporting changes nothing about the fields and templates in the 
database, other than giving each one a `uid` that its file also has.

On each other copy of the site, enable the feature in `live` mode, deploy the files, 
and apply:

```
php index.php schema apply --dry-run
php index.php schema apply
```

The first apply on a copy reports each item as `adopted`: the file is linked to the 
existing field or template of the same name, and nothing else changes.

### Day to day

1. Edit fields and templates in the dev admin as usual. Each save updates the file.
2. Commit the changed files with the code that needs them.
3. Deploy with git, rsync, or whatever already deploys the site.
4. On the other copy, run `schema apply` (or use the admin screen) to review and apply.

Files can also be edited by hand or written by an agent. On a dev site, 
`schema status` then shows the item as `pending` and `schema apply` applies it.

## Commands

```
php index.php schema status [--all] [--json] [name…]
php index.php schema diff [name…]
php index.php schema apply [options] [name…]
php index.php schema export --all | name…
php index.php schema lint
```

| Command  | What it does                                                                        |
|----------|-------------------------------------------------------------------------------------|
| `status` | Lists the items that need attention. `--all` lists every item, `--json` is for scripts. |
| `diff`   | Shows each setting that differs, with the database value and the file value.        |
| `apply`  | Makes the database match the files.                                                 |
| `export` | Writes the named items (or `--all`) from the database to files.                     |
| `lint`   | Checks the files for problems without touching the database.                        |

### Names

Without names, a command is for all fields and templates. 

| Name                    | Meaning                                  |
|-------------------------|------------------------------------------|
| `NAME`                  | The field and the template of that name  |
| `field:NAME`            | Only that field                          |
| `template:NAME`         | Only that template                       |
| `fields` or `templates` | All of that kind                         |

A name that matches nothing is reported as skipped and gives exit status 1.

### Apply options

| Option                | Effect                                                                    |
|-----------------------|---------------------------------------------------------------------------|
| `--dry-run`           | Report what would be done without doing it.                               |
| `--force`             | Also apply files where the database changed since the last sync.          |
| `--allow-destructive` | Allow changes that remove page data.                                      |
| `--allow-delete`      | Delete the fields and templates whose file was removed.                   |
| `--wait[=SECONDS]`    | Wait for another apply to finish, 30 seconds unless given.                |

Without these options, apply does only what is safe: it creates, updates, renames and 
adopts. Everything else is reported and left alone.

### Exit status

| Status | Meaning                                                                        |
|--------|--------------------------------------------------------------------------------|
| 0      | Nothing needs attention.                                                       |
| 1      | An item is blocked, in conflict, was skipped, or its file cannot be read.      |
| 2      | Another apply is running and nothing was done.                                 |

This makes apply usable as a deployment step that fails the deployment when something 
needs a person.

## Statuses

Each item has one status, from comparing three things: its file, the database, and a 
record of both as they were at the last sync.

| Status      | Meaning                                                          | What to do                          |
|-------------|------------------------------------------------------------------|-------------------------------------|
| `synced`    | File and database match.                                         | Nothing.                            |
| `pending`   | The file changed.                                                | Apply.                              |
| `new`       | The file has no item in the database.                            | Apply creates it.                   |
| `adopt`     | The file matches an existing item by name, not yet linked.       | Apply links them.                   |
| `drift`     | The database changed since the last sync.                        | Export, or apply with `--force`.    |
| `conflict`  | Both changed.                                                    | Export or `--force`: one side wins. |
| `untracked` | In the database with no file.                                    | Export.                             |
| `missing`   | Had a file at the last sync and no longer does.                  | Apply with `--allow-delete`, or export to restore the file. |
| `unmanaged` | Of a Fieldtype that schema files do not handle.                  | Nothing, see Fieldtype support.     |
| `blocked`   | The file cannot be applied as it is. The note says why.          | Fix the file, or allow what it asks for. |
| `invalid`   | The file cannot be read.                                         | Fix the file.                       |

No field or template is deleted while any schema file is unreadable.

## File format

One file per item: `/site/schema/fields/NAME.php` and `/site/schema/templates/NAME.php`. 
A file is PHP that returns one array.

```php
<?php namespace ProcessWire;
// Schema file for field "headline"
return [
	'uid' => 'f.hnsk44hxss4p',
	'name' => 'headline',
	'type' => 'FieldtypeText',
	'label' => 'Headline',
	'label.de' => 'Überschrift',
	'flags' => 0,
	'maxlength' => 1024,
	'textformatters' => [
		'TextformatterEntities',
	],
];
```

```php
<?php namespace ProcessWire;
// Schema file for template "basic-page"
return [
	'uid' => 't.4tpbd37hn5jh',
	'name' => 'basic-page',
	'label' => 'Basic Page',
	'flags' => 0,
	'fields' => [
		'title',
		'body',
		'sidebar',
		'images',
	],
	'fieldContexts' => [
		'images' => [
			'columnWidth' => 100,
		],
	],
];
```

- **Files are parsed, never executed.** Only literal values are allowed: strings, 
  numbers, booleans, null and arrays of these. A file with a function call, a variable 
  or a constant is `invalid`.
- **`uid`** is the item's permanent identity, the same on every copy of the site. Leave 
  it out of a file you write by hand and apply adds one. Never copy a `uid` to another file.
- **`name`** should match the file name. `schema lint` reports a file where it does not, 
  and two files with the same name.
- **Settings at their default are left out,** so a file has what was configured and 
  little else.
- **Language values** use the language name as a suffix: `label.de`, `description.fi`.
- **References are by name or path,** never by ID, since IDs differ between copies: 
  templates, fields, roles, permissions and languages by name, pages by path. A page 
  path that does not exist on the installation blocks the item.
- **`fields`** on a template is the ordered list of its fields. `fieldContexts` holds 
  the settings a field has only in that template.

### Renames

To rename, change `name` in the file and rename the file to match, keeping the `uid`. 
Apply renames the existing item, and its page data stays. In dev mode a rename in the 
admin does this for you, and also rewrites the other files that refer to the old name.

Removing a file and adding one under another name with no `uid` is a delete and a 
create, not a rename.

### What apply will not do

- **Change a field's type.** This is not supported yet and the item is `blocked`. Change 
  the type in the admin on each copy, then export on the dev site.
- **Remove page data** without `--allow-destructive`: removing a field from a template 
  whose pages have values in it, or removing an option that pages have selected.
- **Delete** a field or template without `--allow-delete`, or a template that pages use.

## Fieldtype support

Fieldtypes that keep all of their configuration with the field are handled, which covers 
most core Fieldtypes. Those that keep configuration elsewhere take part by implementing 
two hookable methods:

```php
// what this Fieldtype keeps outside of the field's own settings, in a form 
// that is the same on every installation
public function ___getSchemaData(Field $field) {
	return [ 'options' => $this->getMyOptions($field) ]; // getMyOptions() stands for your own code
}

// make the field match that data, honouring the dryRun and allowDestructive options
public function ___applySchemaData(Field $field, array $data, array $options = []) {
	// throw WireException when the data cannot be applied
}
```

`getSchemaData()` returns `null` for no statement (the default), an array to declare 
support (empty when everything is stored with the field), or `false` when fields of the 
type cannot be managed. In core, Options, Repeater, File and Image implement it.

A field of a Fieldtype that has made no statement is `unmanaged`. If you know that a 
Fieldtype keeps everything with the field, add its class name to the `fieldtypes` setting.

## Using from PHP

```php
$schema = $wire->wire(new SchemaFiles());

if($schema->enabled()) {
	// every item: kind, name, uid, status, note, file, fileData, dbData, baseData, item
	foreach($schema->getItems() as $item) {
		if($item['status'] === SchemaFiles::statusSynced) continue;
		echo "$item[status] $item[kind] $item[name]\n";
		// the settings that differ, each [ 'key' => , 'db' => , 'file' => ]
		foreach($schema->getDiff($item) as $d) echo "  $d[key]\n";
	}
}
```

```php
// what an apply would do
$results = $schema->apply([ 'dryRun' => true ]);

// apply two items, waiting up to 10 seconds for another apply to finish
$results = $schema->apply([ 'names' => [ 'field:headline', 'template:basic-page' ], 'wait' => 10 ]);

// write items from the database to their files; no names means all
$results = $schema->export([ 'field:headline' ]);

// each result is [ 'kind' => , 'name' => , 'action' => , 'note' => ]
foreach($results as $r) echo "$r[action] $r[kind] $r[name] $r[note]\n";
```

| Method                      | Returns | Description                                                  |
|-----------------------------|---------|--------------------------------------------------------------|
| `enabled()`                 | bool    | Is the feature enabled?                                      |
| `getSetting($key)`          | mixed   | A setting, with its default. `mode` is `'dev'` or `'live'`.  |
| `path($kind = '')`          | string  | The schema directory, or that of `'fields'` or `'templates'`. |
| `getItems($kind = '')`      | array   | Every item with its status.                                  |
| `getDiff(array $item)`      | array   | The settings that differ for an item from `getItems()`.      |
| `apply(array $options)`     | array   | Apply. Options: `names`, `dryRun`, `force`, `allowDestructive`, `allowDelete`, `wait`. |
| `export(array $names = [])` | array   | Export the named items, or all.                              |
| `lint()`                    | array   | Messages about problems in the files.                        |

Result actions are `created`, `updated`, `renamed`, `deleted`, `adopted`, `written` and 
`unchanged` for what was done; the same after `would ` for a dry run; and `blocked`, 
`invalid`, `drift`, `conflict`, `missing`, `skipped` and `locked` for what was not.

## Notes

- Fields and templates are handled so far. Roles, permissions and pages are not.
- Only one apply runs at a time. A second one returns a `locked` result (exit status 2) 
  unless told to wait.
- The record of the last sync is in the `schema_state` database table. It travels with 
  the database, so a copy of a live database on a dev site has live's record.
- Schema files do not move content. Deleting a field deletes its page data, as it does 
  in the admin.
- The admin screen (Setup > Schema Files) is the `ProcessSchemaFiles` module. It is not 
  installed by default, is for superusers, and does what `status`, `diff`, `apply` and 
  `export` do. The setting in `/site/config.php` is still what enables the feature.
- Commit `/site/schema/` together with the template files that depend on it, so that 
  code and schema deploy as one change.
