<?php namespace ProcessWire;

/**
 * ProcessWire Permissions CLI
 *
 * #pw-summary Read-only command line commands for finding and inspecting permissions.
 * #pw-body =
 * ~~~~~
 * php index.php permissions list
 * php index.php permissions info <name>
 * php index.php permissions find 'sort=name, limit=10' --fields=id,name --json
 * ~~~~~
 * See PagesTypeCli and PagesCli for the implementation.
 * #pw-body
 *
 * ProcessWire 3.x, Copyright 2027 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.280
 *
 */
class PermissionsCli extends PagesTypeCli {

	/**
	 * Name of the API variable that this is for, and the command name
	 *
	 * @var string
	 *
	 */
	protected $name = 'permissions';
}
