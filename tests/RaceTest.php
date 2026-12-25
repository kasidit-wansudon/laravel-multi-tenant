<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Support\Facades\DB;
use OakStack\Tenancy\Models\Tenant;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

class RaceTest extends TestCase
{
    public function test_five_servers_register_the_same_subdomain(): void
    {
        $start = microtime(true) + 1.5;
        $processes = array_map(fn () => new Process(
            [(new PhpExecutableFinder)->find(), __DIR__.'/register.php', self::$directory, $start, 'initech']
        ), range(1, 5));

        array_walk($processes, fn (Process $process) => $process->start());
        array_walk($processes, fn (Process $process) => $process->wait());
        $answers = array_count_values(array_map(fn (Process $process) => $process->getOutput() ?: $process->getErrorOutput(), $processes));
        ksort($answers);

        $this->assertSame(['active' => 1, 'taken' => 4], $answers);
        $this->assertSame(3, Tenant::count());
        $this->note($tenant = Tenant::named('initech'), 'usable');
        $this->assertSame(['usable'], $this->notesOf($tenant));

        if (DB::getDriverName() === 'sqlite') {
            $this->assertCount(3, glob(self::$directory.'/tenants/*'));   // the losers left no database behind
        }
    }
}
