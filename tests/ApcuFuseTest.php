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

    /**
     * A fuse that tolerates 2 melts, blows for 1000 ms, and gives probes 500 ms to report back.
     */
    private function createHalfOpenFuse()
    {
        return new ApcuFuse("testFuse", 2, 5000, 1000, 500);
    }

    /**
     * Some half-open fuses with the same name, as if they were in different processes. The restart period is over.
     */
    private function createHalfOpenFuses($count)
    {
        $fuses = [];
        for ($i = 0; $i < $count; $i++) {
            $fuses[] = $this->createHalfOpenFuse();
        }
        $this->melt($fuses[0], 3);
        $this->assertTrue($fuses[0]->blown());
        self::$nowMS += 1001;
        return $fuses;
    }

    public function testFuseBoxCreatesFuseWithDefaults()
    {
        $fuse = FuseBox::getApcuInstance("testFuse");
        $this->assertInstanceOf(ApcuFuse::class, $fuse);
        $this->assertSame("testFuse", $fuse->getName());
        $this->assertSame(10, $fuse->getM());
        $this->assertSame(100, $fuse->getT());
        $this->assertSame(1000, $fuse->getR());
        $this->assertNull($fuse->getP());
    }

    public function testFuseBoxCreatesHalfOpenFuse()
    {
        $this->assertSame(500, FuseBox::getApcuInstance("testFuse", 1, 2, 3, 500)->getP());
    }

    /**
     * @dataProvider invalidConfigurations
     */
    public function testInvalidConfigurationIsRejected($M, $T, $R, $P = null)
    {
        $this->expectException(\InvalidArgumentException::class);
        new ApcuFuse("testFuse", $M, $T, $R, $P);
    }

    public static function invalidConfigurations()
    {
        return [
            'negative M' => [-1, 100, 1000],
            'zero T' => [10, 0, 1000],
            'negative T' => [10, -1, 1000],
            'negative R' => [10, 100, -1],
            'zero P' => [10, 100, 1000, 0],
            'negative P' => [10, 100, 1000, -1],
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

    public function testHalfOpenFuseOnlyLetsTheProbeThrough()
    {
        list($probe, $other) = $this->createHalfOpenFuses(2);

        $this->assertTrue($probe->ok());
        $this->assertFalse($other->ok());
        // the probe is still let through if it asks again
        $this->assertTrue($probe->ok());
        $this->assertFalse($other->ok());
    }

    public function testFuseIsNotHalfOpenDuringTheRestartPeriod()
    {
        $fuse = $this->createHalfOpenFuse();
        $this->melt($fuse, 3);

        self::$nowMS += 1000;
        $this->assertFalse($fuse->ok());
        self::$nowMS += 1;
        $this->assertTrue($fuse->ok());
    }

    public function testHealingTheProbeRestartsTheFuse()
    {
        list($probe, $other) = $this->createHalfOpenFuses(2);
        $observer = new FuseObserver();
        $probe->attach($observer);

        $this->assertTrue($probe->ok());
        $this->assertSame([], $observer->notifications);
        $probe->heal();
        $this->assertSame(['ok'], $observer->notifications);
        $this->assertTrue($probe->ok());
        $this->assertTrue($other->ok());

        // healing again has no effect
        $probe->heal();
        $this->assertSame(['ok'], $observer->notifications);

        // the previous melts are within the time interval, but don't count anymore
        $this->melt($other, 2);
        $this->assertTrue($other->ok());
        $other->melt();
        $this->assertFalse($other->ok());
    }

    public function testMeltingTheProbeKeepsTheFuseBlownForAnotherRestartPeriod()
    {
        list($probe, $other) = $this->createHalfOpenFuses(2);
        $observer = new FuseObserver();
        $probe->attach($observer);

        $this->assertTrue($probe->ok());
        self::$nowMS += 250;
        $probe->melt();
        $this->assertFalse($probe->ok());
        // the fuse was blown all along
        $this->assertSame([], $observer->notifications);

        self::$nowMS += 1000;
        $this->assertFalse($other->ok());
        $this->assertFalse($probe->ok());
        self::$nowMS += 1;
        $this->assertTrue($other->ok());
        $this->assertFalse($probe->ok());
    }

    public function testProbeThatMeltsRightAwayIsNotLetThroughAgain()
    {
        // as P and R are the same, the fuse is blown until the same time as the probe had to report back
        $fuse = new ApcuFuse("testFuse", 0, 5000, 1000, 1000);
        $fuse->melt();
        self::$nowMS += 1001;

        $this->assertTrue($fuse->ok());
        $fuse->melt();
        $this->assertFalse($fuse->ok());
    }

    public function testAnotherCallBecomesTheProbeIfTheFirstDoesNotReportBack()
    {
        list($probe, $other) = $this->createHalfOpenFuses(2);

        $this->assertTrue($probe->ok());
        self::$nowMS += 500;
        $this->assertFalse($other->ok());
        self::$nowMS += 1;
        $this->assertTrue($other->ok());
        $this->assertFalse($probe->ok());
    }

    public function testProbeThatIsLateStillCountsIfThereIsNoOther()
    {
        list($probe, $other) = $this->createHalfOpenFuses(2);

        $this->assertTrue($probe->ok());
        self::$nowMS += 10000;
        $probe->heal();
        $this->assertTrue($other->ok());
        $this->assertTrue($probe->ok());
    }

    /**
     * @dataProvider reports
     */
    public function testProbeThatIsLateHasNoEffectIfThereIsAnother($report)
    {
        list($late, $probe, $other) = $this->createHalfOpenFuses(3);
        $observer = new FuseObserver();
        $late->attach($observer);

        $this->assertTrue($late->ok());
        self::$nowMS += 501;
        $this->assertTrue($probe->ok());
        $state = apcu_fetch('phuse:testFuse:state');

        $late->$report();
        $this->assertSame($state, apcu_fetch('phuse:testFuse:state'));
        $this->assertSame([], $observer->notifications);
        $this->assertFalse($other->ok());

        $probe->heal();
        $this->assertTrue($other->ok());
    }

    public static function reports()
    {
        return ['heal' => ['heal'], 'melt' => ['melt']];
    }

    public function testHealWithoutAProbeDoesNotTouchApcu()
    {
        $fuses = [
            'ok' => $this->createFuse("okFuse", 2, 5000, 1000),
            'blown' => $this->createFuse("blownFuse", 0, 5000, 1000),
            'half-open, ok' => new ApcuFuse("okHalfOpenFuse", 2, 5000, 1000, 500),
            'half-open, blown' => new ApcuFuse("blownHalfOpenFuse", 0, 5000, 1000, 500),
        ];
        foreach ($fuses as $fuse) {
            $fuse->melt();
        }
        self::$nowMS += 1001;
        $before = apcu_cache_info()['cache_list'];

        foreach ($fuses as $name => $fuse) {
            self::$hook = function () use ($name) {
                self::fail("$name wrote to APCu");
            };
            $fuse->heal();
            self::$hook = null;
        }

        $this->assertSame(array_column($before, 'num_hits', 'info'), array_column(apcu_cache_info()['cache_list'], 'num_hits', 'info'));
    }

    public function testMeltThatIsNotTheProbeNeitherChangesTheFuseNorBecomesTheProbe()
    {
        list($late, $probe) = $this->createHalfOpenFuses(2);
        $state = apcu_fetch('phuse:testFuse:state');

        // this call started before the fuse blew, and only failed now
        $late->melt();
        $this->assertSame($state, apcu_fetch('phuse:testFuse:state'));
        $this->assertTrue($probe->ok());
        $this->assertFalse($late->ok());
    }

    public function testHalfOpenFuseWorksAgainIfApcuIsClearedDuringTheProbe()
    {
        list($probe, $other) = $this->createHalfOpenFuses(2);
        $this->assertTrue($probe->ok());

        apcu_clear_cache();
        $probe->heal();
        $this->assertTrue($probe->ok());
        $this->melt($other, 3);
        $this->assertFalse($probe->ok());
    }

    public function testOnlyOneProcessBecomesTheProbe()
    {
        list($fuse, $otherProcess) = $this->createHalfOpenFuses(2);
        $this->interleave('before', 'apcu_cas', function () use ($otherProcess) {
            $this->assertTrue($otherProcess->ok());
        });

        $this->assertFalse($fuse->ok());
        $this->assertTrue($otherProcess->ok());

        // and the process that lost isn't the probe, so it can't report back
        $fuse->heal();
        $this->assertFalse($fuse->ok());
    }

    public function testProcessThatLosesSeesThatTheProbeRestartedTheFuse()
    {
        list($fuse, $otherProcess) = $this->createHalfOpenFuses(2);
        $this->interleave('before', 'apcu_cas', function () use ($otherProcess) {
            $this->assertTrue($otherProcess->ok());
            $otherProcess->heal();
        });

        $this->assertTrue($fuse->ok());
    }

    /**
     * @dataProvider reports
     */
    public function testReportHasNoEffectIfAnotherProcessBecomesTheProbeInTheMeantime($report)
    {
        list($late, $otherProcess) = $this->createHalfOpenFuses(2);
        $this->assertTrue($late->ok());

        self::$nowMS += 501;
        $this->interleave('before', 'apcu_cas', function () use ($otherProcess) {
            $this->assertTrue($otherProcess->ok());
        });
        $late->$report();

        $this->assertFalse($late->ok());
        $this->assertTrue($otherProcess->ok());
    }

    /**
     * @requires extension pcntl
     * @requires extension posix
     */
    public function testManyProcessesMakeASingleProbe()
    {
        self::$nowMS = null;
        for ($round = 0; $round < 20; $round++) {
            $create = function () use ($round) {
                return new ApcuFuse("probe$round", 0, 1000, 30, 60000);
            };
            $create()->melt();
            $start = \microtime(true) + 0.06;
            // they all ask at the same time, right after the restart period, and the probe never reports back
            $this->inProcesses(8, function () use ($create, $start, $round) {
                $fuse = $create();
                while (\microtime(true) < $start);
                for ($i = 0; $i < 100; $i++) {
                    if ($fuse->ok()) {
                        \apcu_inc("let through$round:" . posix_getpid());
                    }
                }
            });
            $keys = preg_grep("/^let through$round:/", array_column(apcu_cache_info()['cache_list'], 'info'));
            $this->assertCount(1, $keys, "Round $round");
        }
    }

    /**
     * @requires extension pcntl
     * @requires extension posix
     */
    public function testProbeThatDiesIsReplaced()
    {
        self::$nowMS = null;
        $fuse = new ApcuFuse("dead", 0, 1000, 20, 500);
        $fuse->melt();
        usleep(30000);
        $start = \microtime(true);
        $this->inProcesses(1, function () {
            // the process is killed after this
            \apcu_store('let through', (new ApcuFuse("dead", 0, 1000, 20, 500))->ok());
        });
        $this->assertTrue(apcu_fetch('let through'));

        $this->assertFalse($fuse->ok());
        while (!$fuse->ok() && \microtime(true) - $start < 5) {
            usleep(1000);
        }
        // allow 1ms, as the fuse rounds to the nearest millisecond
        $this->assertGreaterThanOrEqual(0.499, \microtime(true) - $start);
        $fuse->heal();
        $this->assertTrue((new ApcuFuse("dead", 0, 1000, 20, 500))->ok());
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
