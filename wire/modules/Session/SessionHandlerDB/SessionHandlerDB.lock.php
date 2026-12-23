<?php namespace ProcessWire;

/**
 * CLI fixture for SessionHandlerDB.test.php: another process that holds a session's lock
 *
 * Usage: php SessionHandlerDB.lock.php --session-lock-fixture <site index.php> <lock name> <seconds>
 *
 */
if(PHP_SAPI !== 'cli' || ($_SERVER['argv'][1] ?? '') !== '--session-lock-fixture') return;

list(, , $wiretestIndex, $wiretestName, $wiretestSeconds) = $_SERVER['argv'];
$_SERVER['argv'] = [$wiretestIndex]; // so that the booted site doesn't see a CLI command
$_SERVER['argc'] = 1;
chdir(dirname($wiretestIndex));
require($wiretestIndex);

$wiretestQuery = wire()->database->prepare('SELECT GET_LOCK(:name, 5)');
$wiretestQuery->bindValue(':name', $wiretestName);
$wiretestQuery->execute();
echo (int) $wiretestQuery->fetchColumn() === 1 ? "locked\n" : "failed\n";
flush();
usleep((int) ($wiretestSeconds * 1000000)); // the lock is released when this process ends
