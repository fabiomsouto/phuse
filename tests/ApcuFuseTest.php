<?php

namespace fabiomsouto\phuse;

/**
 * Class ApcuFuseTest
 */
class ApcuFuseTest extends FuseTestCase
{
    protected function createFuse($name, $M, $T, $R)
    {
        return new ApcuFuse($name, $M, $T, $R);
    }

    public function testFuseBoxCreatesFuseWithDefaults()
    {
        $fuse = FuseBox::getApcuInstance("testFuse");
        $this->assertInstanceOf(ApcuFuse::class, $fuse);
        $this->assertSame("testFuse", $fuse->getName());
        $this->assertSame(10, $fuse->getM());
        $this->assertSame(100, $fuse->getT());
        $this->assertSame(1000, $fuse->getR());
    }

    /**
     * @dataProvider invalidConfigurations
     */
    public function testInvalidConfigurationIsRejected($M, $T, $R)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createFuse("testFuse", $M, $T, $R);
    }

    public static function invalidConfigurations()
    {
        return [
            'negative M' => [-1, 100, 1000],
            'zero T' => [10, 0, 1000],
            'negative T' => [10, -1, 1000],
            'negative R' => [10, 100, -1],
        ];
    }

    public function testFuseThatToleratesNoMelts()
    {
        $fuse = $this->createFuse("testFuse", 0, 100, 1000);
        $this->assertTrue($fuse->ok());
        $fuse->melt();
        $this->assertTrue($fuse->blown());
    }

    public function testKeysArePrefixed()
    {
        $this->melt($this->createFuse("testFuse", 1, 100, 1000), 2);

        $keys = array_column(apcu_cache_info()['cache_list'], 'info');
        sort($keys);
        $this->assertSame([
            'phuse:testFuse:counter',
            'phuse:testFuse:melt:0',
            'phuse:testFuse:melt:1',
            'phuse:testFuse:state',
        ], $keys);
    }

    public function testUnexpectedValueInApcuIsIgnored()
    {
        apcu_store('phuse:testFuse:state', 'not a number');
        $fuse = $this->createFuse("testFuse", 1, 100, 1000);
        $this->melt($fuse, 2);
        $this->assertTrue($fuse->ok());
    }

    public function testFuseForgetsItsStateWhenApcuIsCleared()
    {
        $fuse = $this->createFuse("testFuse", 1, 100, 1000);
        $this->melt($fuse, 2);
        $this->assertTrue($fuse->blown());

        apcu_clear_cache();
        $this->assertTrue($fuse->ok());
        $this->melt($fuse, 2);
        $this->assertTrue($fuse->blown());
    }

    public function testMeltsFromAnotherProcessAtTheSameTimeAllCount()
    {
        $fuse = $this->createFuse("testFuse", 2, 100, 1000);
        $otherProcess = $this->createFuse("testFuse", 2, 100, 1000);

        // the other process melts after this one got a slot, but before it used it
        $this->interleave('before', 'apcu_store', function () use ($otherProcess) {
            $this->melt($otherProcess, 2);
            $this->assertTrue($otherProcess->ok());
        });
        $fuse->melt();

        $this->assertTrue($fuse->blown());
        $this->assertTrue($otherProcess->blown());
    }

    public function testOnlyOneProcessBlowsTheFuse()
    {
        $fuse = $this->createFuse("testFuse", 2, 100, 1000);
        $otherProcess = $this->createFuse("testFuse", 2, 100, 1000);
        $observer = new FuseObserver();
        $otherObserver = new FuseObserver();
        $fuse->attach($observer);
        $otherProcess->attach($otherObserver);

        $this->melt($fuse, 2);
        $this->interleave('before', 'apcu_cas', function () use ($otherProcess) {
            $otherProcess->melt();
        });
        $fuse->melt();

        $this->assertTrue($fuse->blown());
        $this->assertSame([], $observer->notifications);
        $this->assertSame(['blown'], $otherObserver->notifications);
    }

    public function testOnlyOneProcessRestartsTheFuse()
    {
        $fuse = $this->createFuse("testFuse", 2, 100, 1000);
        $otherProcess = $this->createFuse("testFuse", 2, 100, 1000);
        $this->melt($fuse, 3);
        $observer = new FuseObserver();
        $otherObserver = new FuseObserver();
        $fuse->attach($observer);
        $otherProcess->attach($otherObserver);

        self::$nowMS += 1001;
        $this->interleave('before', 'apcu_cas', function () use ($otherProcess) {
            $this->assertTrue($otherProcess->ok());
        });

        $this->assertTrue($fuse->ok());
        $this->assertSame([], $observer->notifications);
        $this->assertSame(['ok'], $otherObserver->notifications);
    }

    public function testSlowRestartDoesNotUndoANewerBlow()
    {
        $fuse = $this->createFuse("testFuse", 2, 100, 1000);
        $otherProcess = $this->createFuse("testFuse", 2, 100, 1000);
        $this->melt($fuse, 3);

        self::$nowMS += 1001;
        $this->interleave('before', 'apcu_cas', function () use ($otherProcess) {
            $this->assertTrue($otherProcess->ok());
            $this->melt($otherProcess, 3);
        });

        $this->assertTrue($fuse->blown());
        $this->assertTrue($otherProcess->blown());
    }

    public function testSlowMeltDoesNotBlowAFuseThatRestartedInTheMeantime()
    {
        $fuse = $this->createFuse("testFuse", 2, 5000, 1000);
        $otherProcess = $this->createFuse("testFuse", 2, 5000, 1000);

        $this->melt($fuse, 2);
        $this->interleave('before', 'apcu_cas', function () use ($otherProcess) {
            $otherProcess->melt();
            self::$nowMS += 1001;
            $this->assertTrue($otherProcess->ok());
        });
        $fuse->melt();

        $this->assertTrue($fuse->ok());
    }

    /**
     * @requires extension pcntl
     * @requires extension posix
     */
    public function testBurstFromManyProcessesBlowsTheFuseOnce()
    {
        self::$nowMS = null;
        $rounds = 50;
        $start = \microtime(true) + 0.2;

        // in each round, each process melts once at the same time. it takes all the melts to blow the fuse.
        $this->inProcesses(11, function () use ($rounds, $start) {
            for ($round = 0; $round < $rounds; $round++) {
                $fuse = $this->createFuse("burst$round", 10, 60000, 600000);
                $fuse->attach(new FuseObserver(function () use ($round) {
                    \apcu_inc("notifications$round");
                }));
                while (\microtime(true) < $start + $round * 0.005);
                $fuse->melt();
            }
        });

        for ($round = 0; $round < $rounds; $round++) {
            $this->assertTrue($this->createFuse("burst$round", 10, 60000, 600000)->blown(), "Round $round");
            $this->assertSame(1, apcu_fetch("notifications$round"), "Round $round");
        }
    }

    /**
     * @requires extension pcntl
     * @requires extension posix
     */
    public function testManyProcessesRestartTheFuseOnce()
    {
        self::$nowMS = null;
        for ($round = 0; $round < 10; $round++) {
            $this->createFuse("restart$round", 0, 1000, 50)->melt();
            $this->inProcesses(8, function () use ($round) {
                $fuse = $this->createFuse("restart$round", 0, 1000, 50);
                $fuse->attach(new FuseObserver(function () use ($round) {
                    \apcu_inc("notifications$round");
                }));
                while ($fuse->blown());
            });
            $this->assertSame(1, apcu_fetch("notifications$round"), "Round $round");
        }
    }

    /**
     * Runs the callback in a number of processes that share the APCu memory, and waits for them.
     */
    private function inProcesses($count, callable $callback)
    {
        $pids = [];
        for ($i = 0; $i < $count; $i++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('Could not fork');
            }
            if ($pid === 0) {
                // whatever happens, don't let the child run the rest of the tests, nor PHPUnit's shutdown
                $signal = SIGTERM;
                try {
                    $callback();
                    $signal = SIGKILL;
                } catch (\Throwable $e) {
                    fwrite(STDERR, $e);
                }
                posix_kill(posix_getpid(), $signal);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            // SIGTERM, or anything else, means that the callback failed
            $this->assertTrue(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL);
        }
    }
}
