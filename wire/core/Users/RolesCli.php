<?php namespace ProcessWire;

/**
 * ProcessWire Roles CLI
 *
 * #pw-summary Read-only command line commands for finding and inspecting roles.
 * #pw-body =
 * ~~~~~
 * php index.php roles list
 * php index.php roles info <name>
 * php index.php roles find 'sort=name, limit=10' --fields=id,name --json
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
class RolesCli extends PagesTypeCli {

	/**
	 * Name of the API variable that this is for, and the command name
	 *
	 * @var string
	 *
	 */
	protected $name = 'roles';
}
