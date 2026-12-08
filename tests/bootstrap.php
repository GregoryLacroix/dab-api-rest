<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

// Charge .env puis .env.test (APP_ENV=test est imposé par phpunit.dist.xml, même si .env dit « prod »)
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
