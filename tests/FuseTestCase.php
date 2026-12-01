<?php

namespace fabiomsouto\phuse;

use PHPUnit\Framework\TestCase;
use SplSubject;

/**
 * Shadows the native function for the code under test, so that tests can control the clock.
 * Falls back to the real clock if no time is set.
 */
function microtime($asFloat = false)
{
    return FuseTestCase::$nowMS === null ? \microtime($asFloat) : FuseTestCase::$nowMS / 1000;
}

/**
 * Shadow the native functions for the code under test, so that tests can act as another process in between two calls.
 */
function apcu_store($key, $value)
{
    return FuseTestCase::callWithHook('apcu_store', [$key, $value]);
}

function apcu_inc($key)
{
    return FuseTestCase::callWithHook('apcu_inc', [$key]);
}

function apcu_cas($key, $old, $new)
{
    return FuseTestCase::callWithHook('apcu_cas', [$key, $old, $new]);
}

/**
 * Class FuseTestCase
 * The behaviour that every fuse must have.
 */
abstract class FuseTestCase extends TestCase
{
    // the current time in milliseconds, or null to use the real clock
    public static $nowMS;
    // called before and after each write to APCu, if set
    public static $hook;

    /**
     * @return Fuse
     */
    abstract protected function createFuse($name, $M, $T, $R);

    public static function callWithHook($function, array $arguments)
    {
        if (self::$hook !== null) {
            call_user_func(self::$hook, 'before', $function);
        }
        $result = call_user_func_array('\\' . $function, $arguments);
        if (self::$hook !== null) {
            call_user_func(self::$hook, 'after', $function);
        }
        return $result;
    }

    protected function setUp(): void
    {
        if (!apcu_enabled()) {
            self::fail('These tests need APCu. Is apc.enable_cli=1 set in your php.ini?');
        }
        apcu_clear_cache();
        self::$nowMS = 1000000;
        self::$hook = null;
    }

    protected function tearDown(): void
    {
        self::$nowMS = null;
        self::$hook = null;
    }

    public function testGetters()
    {
        $fuse = $this->createFuse("testFuse", 1, 2, 3);
        $this->assertSame("testFuse", $fuse->getName());
        $this->assertSame(1, $fuse->getM());
        $this->assertSame(2, $fuse->getT());
        $this->assertSame(3, $fuse->getR());
    }

    public function testNewFuseIsOk()
    {
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
        $this->assertTrue($fuse->ok());
        $this->assertFalse($fuse->blown());
    }

    public function testFuseToleratesMMeltsAndBlowsOnTheNext()
    {
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
        $this->melt($fuse, 10);
        $this->assertTrue($fuse->ok());
        $this->assertFalse($fuse->blown());

        $fuse->melt();
        $this->assertFalse($fuse->ok());
        $this->assertTrue($fuse->blown());
    }

    public function testMeltsOutsideTheWindowDoNotCount()
    {
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 1, 10000, 200);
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
        $fuse = $this->createFuse("testFuse", 2, 5000, 100);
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
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 1, 100, 1000);
        $this->melt($fuse, 2);

        // nobody checks the fuse before it melts again
        self::$nowMS += 1001;
        $fuse->melt();
        self::$nowMS += 1;
        $this->assertTrue($fuse->ok());
        $fuse->melt();
        $this->assertTrue($fuse->blown());
    }

    public function testStateIsSharedBetweenFusesWithTheSameName()
    {
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
        $same = $this->createFuse("testFuse", 10, 100, 1000);
        $other = $this->createFuse("otherFuse", 10, 100, 1000);
        $this->melt($fuse, 11);

        $this->assertTrue($same->blown());
        $this->assertFalse($other->blown());
    }

    public function testObserverIsNotifiedOnceWhenFuseBlows()
    {
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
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

    protected function melt(Fuse $fuse, $times)
    {
        for ($i = 0; $i < $times; $i++) {
            $fuse->melt();
        }
    }

    /**
     * Runs the callback once, as if another process ran it right before, or after, the code under test calls an APCu
     * function that writes.
     */
    protected function interleave($when, $function, callable $callback)
    {
        self::$hook = function ($calledWhen, $calledFunction) use ($when, $function, $callback) {
            if ($calledWhen === $when && $calledFunction === $function) {
                // the callback might call the same function, so don't recurse
                self::$hook = null;
                $callback();
            }
        };
    }
}
