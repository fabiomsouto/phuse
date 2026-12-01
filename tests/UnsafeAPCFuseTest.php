<?php

namespace fabiomsouto\phuse;

/**
 * Class UnsafeAPCFuseTest
 */
class UnsafeAPCFuseTest extends FuseTestCase
{
    protected function createFuse($name, $M, $T, $R)
    {
        return new UnsafeAPCFuse($name, $M, $T, $R);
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

    public function testCheckFromAnotherProcessWhileBlowingDoesNotRestartTheFuse()
    {
        $fuse = $this->createFuse("testFuse", 10, 100, 1000);
        $otherProcess = $this->createFuse("testFuse", 10, 100, 1000);
        self::$hook = function ($when) use ($otherProcess) {
            // checking might write to APC too, so don't recurse
            $hook = self::$hook;
            self::$hook = null;
            if ($when === 'after') {
                $otherProcess->blown();
            }
            self::$hook = $hook;
        };
        $this->melt($fuse, 11);
        self::$hook = null;

        $this->assertTrue($fuse->blown());
        $this->assertTrue($otherProcess->blown());
    }
}
