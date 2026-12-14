<?php
$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require dirname(__DIR__) . '/index.php';

$LOGIN = new \SnappyMail\SASL\Login;
$LOGIN->base64 = true;
var_dump($LOGIN->authenticate('john', 'doe', 'VXNlcm5hbWU6'));
var_dump($LOGIN->authenticate('john', 'doe', 'VXNlcm5hbWU6CG'));
var_dump($LOGIN->challenge('UGFzc3dvcmQ6'));
