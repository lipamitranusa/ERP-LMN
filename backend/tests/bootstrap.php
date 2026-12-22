<?php

use Tests\DatabaseRunLock;

require_once __DIR__.'/../vendor/autoload.php';

DatabaseRunLock::acquire();
