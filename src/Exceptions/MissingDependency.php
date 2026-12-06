<?php

namespace Eznix86\Computer\Exceptions;

class MissingDependency extends ComputerException
{
    public static function package(string $package, string $feature): self
    {
        return new self("{$feature} needs {$package}. Run: composer require {$package}");
    }
}
