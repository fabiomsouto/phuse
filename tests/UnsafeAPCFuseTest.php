<?php

namespace fabiomsouto\phuse;

use PHPUnit\Framework\TestCase;
use SplObserver;
use SplSubject;

/**
 * Shadows the native function for the code under test, so that tests can control the clock.
 * Falls back to the real clock if no time is set.
 */
function microtime($asFloat = false)
{
    return UnsafeAPCFuseTest::$nowMS === null ? \microtime($asFloat) : UnsafeAPCFuseTest::$nowMS / 1000;
}

/**
 * Shadows the native function for the code under test, so that tests can simulate what another
 * process would see in between two writes.
 */
function apcu_store($key, $value)
{
    $result = \apcu_store($key, $value);
    if (UnsafeAPCFuseTest::$afterStore !== null) {
        call_user_func(UnsafeAPCFuseTest::$afterStore);
    }
    return $result;
}

/**
 * Class FuseObserver
 * Records the state of the fuse on each notification, and optionally reacts to it.
 */
class FuseObserver implements SplObserver
{
    public $notifications = [];
    private $reaction;

    public function __construct(?callable $reaction = null)
    {
        $this->reaction = $reaction;
    }

    public function update(SplSubject $subject): void
    {
        $this->notifications[] = $subject->blown() ? 'blown' : 'ok';
        if ($this->reaction !== null) {
            call_user_func($this->reaction, $subject, $this);
        }
    }
}

/**
 * Class UnsafeAPCFuseTest
 */
class UnsafeAPCFuseTest extends TestCase
{
    // the current time in milliseconds, or null to use the real clock
    public static $nowMS;
    // called after each write to APC, if set
    public static $afterStore;

    protected function setUp(): void
    {
        if (!apcu_enabled()) {
            self::fail('These tests need APCu. Is apc.enable_cli=1 set in your php.ini?');
        }
        apcu_clear_cache();
        self::$nowMS = 1000000;
        self::$afterStore = null;
    }

    protected function tearDown(): void
    {
        self::$nowMS = null;
        self::$afterStore = null;
    }

    public function testCreateFuse()
    {
        $this->assertInstanceOf(UnsafeAPCFuse::class, new UnsafeAPCFuse("testFuse", 10, 100, 1000));
    }

    public function testFuseBoxCreatesFuseWithDefaults()
    {
        $fuse = FuseBox::getUnsafeApcInstance("testFuse");
        $this->assertInstanceOf(UnsafeAPCFuse::class, $fuse);
        $this->assertSame("testFuse", $fuse->getName());
        $this->assertSame(10, $fuse->getM());
        $this->assertSame(100, $fuse->getT());
        $this->assertSame(1000, $fuse->getR());
    }

    public function testGetters()
    {
        $fuse = FuseBox::getUnsafeApcInstance("testFuse", 1, 2, 3);
        $this->assertSame("testFuse", $fuse->getName());
        $this->assertSame(1, $fuse->getM());
        $this->assertSame(2, $fuse->getT());
        $this->assertSame(3, $fuse->getR());
    }

    public function testNewFuseIsOk()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $this->assertTrue($fuse->ok());
        $this->assertFalse($fuse->blown());
    }

    public function testFuseToleratesMMeltsAndBlowsOnTheNext()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $this->melt($fuse, 10);
        $this->assertTrue($fuse->ok());
        $this->assertFalse($fuse->blown());

        $fuse->melt();
        $this->assertFalse($fuse->ok());
        $this->assertTrue($fuse->blown());
    }

    public function testMeltsOutsideTheWindowDoNotCount()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $this->melt($fuse, 10);

        self::$nowMS += 100;
        $this->melt($fuse, 10);
        $this->assertTrue($fuse->ok());

        self::$nowMS += 99;
        $fuse->melt();
        $this->assertTrue($fuse->blown());
    }

    public function testFuseRecoversAfterRestartPeriod()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $this->melt($fuse, 11);

        self::$nowMS += 1000;
        $this->assertTrue($fuse->blown());
        $this->assertFalse($fuse->ok());

        self::$nowMS += 1;
        $this->assertFalse($fuse->blown());
        $this->assertTrue($fuse->ok());
    }

    public function testFuseRecoversWithTheRealClock()
    {
        self::$nowMS = null;
        $fuse = new UnsafeAPCFuse("testFuse", 1, 10000, 200);
        $start = \microtime(true);
        $this->melt($fuse, 2);
        $this->assertTrue($fuse->blown());

        while ($fuse->blown() && \microtime(true) - $start < 5) {
            usleep(5000);
        }
        $this->assertTrue($fuse->ok());
        // allow 1ms, as the fuse rounds to the nearest millisecond
        $this->assertGreaterThanOrEqual(0.199, \microtime(true) - $start);
    }

    public function testRecoveryForgetsPreviousMelts()
    {
        // the restart period is shorter than the window, so the old melts would still count
        $fuse = new UnsafeAPCFuse("testFuse", 2, 5000, 100);
        $this->melt($fuse, 3);

        self::$nowMS += 101;
        $this->assertTrue($fuse->ok());
        $this->melt($fuse, 2);
        $this->assertTrue($fuse->ok());
        $fuse->melt();
        $this->assertTrue($fuse->blown());
    }

    public function testMeltingABlownFuseDoesNotDelayTheRestart()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $this->melt($fuse, 11);

        for ($elapsed = 0; $elapsed < 1000; $elapsed += 5) {
            self::$nowMS += 5;
            $fuse->melt();
            $this->assertTrue($fuse->blown());
        }

        self::$nowMS += 1;
        $this->assertTrue($fuse->ok());
    }

    public function testMeltAfterRestartPeriodCountsTowardsANewWindow()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 1, 100, 1000);
        $this->melt($fuse, 2);

        // nobody checks the fuse before it melts again
        self::$nowMS += 1001;
        $fuse->melt();
        $this->assertTrue($fuse->ok());
        $fuse->melt();
        $this->assertTrue($fuse->blown());
    }

    public function testStateIsSharedBetweenFusesWithTheSameName()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $same = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $other = new UnsafeAPCFuse("otherFuse", 10, 100, 1000);
        $this->melt($fuse, 11);

        $this->assertTrue($same->blown());
        $this->assertFalse($other->blown());
    }

    public function testCheckFromAnotherProcessWhileBlowingDoesNotRestartTheFuse()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $otherProcess = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        self::$afterStore = function () use ($otherProcess) {
            // checking might write to APC too, so don't recurse
            $callback = self::$afterStore;
            self::$afterStore = null;
            $otherProcess->blown();
            self::$afterStore = $callback;
        };
        $this->melt($fuse, 11);
        self::$afterStore = null;

        $this->assertTrue($fuse->blown());
        $this->assertTrue($otherProcess->blown());
    }

    public function testObserverIsNotifiedOnceWhenFuseBlows()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $observer = new FuseObserver();
        $fuse->attach($observer);

        $this->melt($fuse, 10);
        $this->assertSame([], $observer->notifications);

        // only the first of these blows the fuse
        $this->melt($fuse, 5);
        $this->assertSame(['blown'], $observer->notifications);
    }

    public function testObserverIsNotifiedOnceWhenFuseRestarts()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $this->melt($fuse, 11);
        $observer = new FuseObserver();
        $fuse->attach($observer);

        self::$nowMS += 1001;
        $fuse->ok();
        $fuse->ok();
        $this->assertSame(['ok'], $observer->notifications);
    }

    public function testObserverThatMeltsTheFuseDoesNotRecurse()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $observer = new FuseObserver(function (SplSubject $fuse, FuseObserver $observer) {
            if (count($observer->notifications) > 10) {
                throw new \LogicException('Runaway recursion');
            }
            $fuse->melt();
        });
        $fuse->attach($observer);

        $this->melt($fuse, 11);
        $this->assertSame(['blown'], $observer->notifications);
    }

    public function testObserverAttachDetach()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $observer = new FuseObserver();

        // attaching twice has no effect
        $fuse->attach($observer);
        $fuse->attach($observer);
        $fuse->notify();
        $this->assertCount(1, $observer->notifications);

        $fuse->detach($observer);
        $fuse->notify();
        $this->assertCount(1, $observer->notifications);

        // and detaching an unknown observer is harmless
        $fuse->detach($observer);
    }

    public function testObserverThatDetachesItselfDoesNotAffectOthers()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $oneShot = new FuseObserver(function (SplSubject $fuse, FuseObserver $observer) {
            $fuse->detach($observer);
        });
        $second = new FuseObserver();
        $third = new FuseObserver();
        $fuse->attach($oneShot);
        $fuse->attach($second);
        $fuse->attach($third);

        $fuse->notify();
        $fuse->notify();
        $this->assertCount(1, $oneShot->notifications);
        $this->assertCount(2, $second->notifications);
        $this->assertCount(2, $third->notifications);
    }

    public function testObserverThatTriggersANotificationDoesNotAffectOthers()
    {
        $fuse = new UnsafeAPCFuse("testFuse", 10, 100, 1000);
        $first = new FuseObserver(function (SplSubject $fuse, FuseObserver $observer) {
            if (count($observer->notifications) === 1) {
                $fuse->notify();
            }
        });
        $second = new FuseObserver();
        $third = new FuseObserver();
        $fuse->attach($first);
        $fuse->attach($second);
        $fuse->attach($third);

        $fuse->notify();
        $this->assertCount(2, $first->notifications);
        $this->assertCount(2, $second->notifications);
        $this->assertCount(2, $third->notifications);
    }

    private function melt(Fuse $fuse, $times)
    {
        for ($i = 0; $i < $times; $i++) {
            $fuse->melt();
        }
    }
}
