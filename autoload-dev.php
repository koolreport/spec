<?php
// For working on koolreport/spec without Composer (e.g. the AI eval): maps koolreport\spec\ to src/.
// A Composer install uses the "autoload" section of composer.json instead.
spl_autoload_register(function ($class) {
    if (strpos($class, "koolreport\\spec\\") === 0) {
        $file = __DIR__ . "/src/" . str_replace("\\", "/", substr($class, strlen("koolreport\\spec\\"))) . ".php";
        if (is_file($file)) {
            require $file;
        }
    }
});
