<?php
declare(strict_types=1);

require_once __DIR__ . '/modolus/autoload.php';

use Modolus\Kernel;
use Modolus\Signal;

$signal = new Signal($_SERVER, $_GET, $_POST, (string) file_get_contents('php://input'));
$kernel = new Kernel(__DIR__);
$kernel->handle($signal);
