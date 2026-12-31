<?php

namespace Spatie\Backup\Tests\TestSupport;

use Spatie\DbDumper\Databases\MySql;

class FakeDbDumper extends MySql
{
    public function dumpToFile(string $dumpFile): void
    {
        file_put_contents($dumpFile, "dump of {$this->dbName} on {$this->host}");
    }
}
