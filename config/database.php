<?php

use Illuminate\Database\Capsule\Manager as Capsule;

$database = new Capsule;

$database->addConnection([
    'driver' => 'sqlite',
    'database' => __DIR__ . '/../database/doy-tasker.sqlite',
    'prefix' => '',
]);

$database->setAsGlobal();
$database->bootEloquent();

return $database;