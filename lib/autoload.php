<?php

declare(strict_types=1);

// Autoloader for the BertaWeb namespace: BertaWeb\Foo is lib/Foo.php.
spl_autoload_register(static function (string $class): void {
    $prefix = 'BertaWeb\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
