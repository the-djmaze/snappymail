<?php
define('ROOT_DIR', dirname(__DIR__));
chdir(ROOT_DIR);

define('APP_VERSION_PATH', 'snappymail/v/0.0.0');
define('APP_VERSION_ROOT_PATH', ROOT_DIR . '/' . APP_VERSION_PATH . '/');
define('SNAPPYMAIL_LIBRARIES_PATH', APP_VERSION_ROOT_PATH . 'app/libraries/');

umask(0022);
