<?php namespace ProcessWire;

/**
 * ProcessWire core files class map relative to wire/core/
 * 
 * This excludes classes that are loaded on every run, see wire/core/boot.php for those. 
 * 
 * Indexes are class names (in ProcessWire namespace)
 * 
 * Values are any of the following:
 * 
 * - Filename relative to wire/core/, i.e. `DirName/ClassName/ClassName.php`
 * - Dirname followed by `>`, i.e. `DirName>` to translate to: `DirName/ClassName/ClassName.php`
 * - Dirname followed by `/`, i.e. `DirName/` to translate to: `DirName/ClassName.php`
 * 
 */

return [ // please keep alphabetical A-Z
	'AdminThemeFramework' => 'Admin/',
	'Breadcrumb' => 'Admin/',
	'Breadcrumbs' => 'Admin/',
	'CacheFile' => 'WireCache/',
	'ConfigurableModule' => 'Module/',
	'Database' => 'Database/', // deprecated
	'DatabaseMysqli' => 'Database/', // deprecated
	'DatabaseQuerySelectFulltext' => 'DatabaseQuery/',
	'DatabaseStopwords' => 'WireDatabase/',
	'FieldsArray' => 'Fields/',
	'FieldsCli' => 'Fields/',
	'FieldSelectorInfo' => 'Field/',
	'FieldsTableTools' => 'Fields/',
	'FileCompiler' => 'Tools/',
	'FileCompilerModule' => 'Module/',
	'FileLog' => 'Log/',
	'FileValidatorModule' => 'Module>',
	'ImageInspector' => 'Image/',
	'ImageSizer' => 'Image/',
	'ImageSizerEngine' => 'Image/',
	'ImageSizerEngineGD' => 'Image/',
	'InputfieldsArray' => 'Inputfield/',
	'MarkupFieldtype' => 'Fieldtype/',
	'MarkupQA' => 'Tools>',
	'ModuleJS' => 'Module>',
	'NullField' => 'Field/',
	'PageAccess' => 'Page/',
	'PageAction' => 'Module/',
	'PageArrayIterator' => 'PageArray/',
	'Pagefile' => 'Pagefiles/',
	'PagefileExtra' => 'Pagefiles/',
	'Pagefiles' => 'Pagefiles/',
	'PagefilesManager' => 'Page/',
	'PageFinder' => 'PageFinder/',
	'PageFinder2' => 'PageFinder/',
	'PagesCli' => 'Pages/',
	'PagesExportImport' => 'Pages/',
	'Pageimage' => 'Pageimages/',
	'PageimageDebugInfo' => 'Pageimages/',
	'Pageimages' => 'Pageimages/',
	'PageimageVariations' => 'Pageimages/',
	'PageProperties' => 'Page/',
	'PagesTypeCli' => 'Pages/',
	'PageValues' => 'Page/',
	'Password' => 'Tools>',
	'PermissionsCli' => 'Users/',
	'ProcessWireCli' => 'Tools/',
	'Punycode' => 'Sanitizer/',
	'PWGIF' => 'Image/',
	'PWPNG' => 'Image/',
	'RolesCli' => 'Users/',
	'SearchableModule' => 'Module>',
	'SchemaFiles' => 'SchemaFiles/',
	'SchemaFilesFields' => 'SchemaFiles/',
	'SchemaFilesFile' => 'SchemaFiles/',
	'SchemaFilesItems' => 'SchemaFiles/',
	'SchemaFilesReferences' => 'SchemaFiles/',
	'SchemaFilesState' => 'SchemaFiles/',
	'SchemaFilesTemplates' => 'SchemaFiles/',
	'Selector' => 'Selectors/',
	'TemplatesCli' => 'Templates/',
	'Textformatter' => 'Module>',
	'Tfa' => 'Module>', // Trailing '>' translates to Module/Tfa/Tfa.php
	'UsersCli' => 'Users/',
	'WireAction' => 'Module/',
	'WireApiDocs' => 'Tools>',
	'WireCacheDatabase' => 'WireCache/',
	'WireCacheInterface' => 'WireCache/',
	'WireCliRequest' => 'Tools>',
	'WireDatabaseBackup' => 'WireDatabase/',
	'WireDatabaseSchemaLog' => 'WireDatabase/',
	'WireDatabaseSchemaReplay' => 'WireDatabase/',
	'WireDatabaseDialect' => 'WireDatabase/',
	'WireDatabaseDialectMySQL' => 'WireDatabase/',
	'WireDatabaseDialectPgsql' => 'WireDatabase/',
	'WireDatabaseDialectSQLite' => 'WireDatabase/',
	'WireDatabasePgsqlException' => 'WireDatabase/',
	'WireDatabasePgsqlStatement' => 'WireDatabase/',
	'WireDatabasePgsqlTranslator' => 'WireDatabase/',
	'WireDatabaseSQLiteException' => 'WireDatabase/',
	'WireDatabaseSQLiteStatement' => 'WireDatabase/',
	'WireDatabaseSQLiteTranslator' => 'WireDatabase/',
	'WireDatabasePDOStatement' => 'WireDatabase/',
	'WireDataDB' => 'WireData/',
	'WireDebugInfo' => 'Debug/',
	'WireHttp' => 'Tools>',
	'WireHttpMulti' => 'Tools/WireHttp>',
	'WireInputDataCookie' => 'WireInput/',
	'WireLogCli' => 'Log/',
	'WireMail' => 'WireMail/',
	'WireMailInterface' => 'WireMail/',
	'WireMarkupFileRegions' => 'Tools/WireMarkupRegions/', // deprecated
	'WireMarkupRegions' => 'Tools>',
	'WireNumberTools' => 'Tools>',
	'WireRandom' => 'Tools>',
	'WireSessionHandler' => 'Session/',
	'WireSessionHandlerAdaptor' => 'Session/',
	'WireTempDir' => 'Tools>',
	'WireTextTools' => 'Tools>',
	'WireUpload' => 'Tools>',
];
