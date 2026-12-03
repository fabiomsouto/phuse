<?php

namespace fabiomsouto\phuse;

/**
 * A fuse box is a factory for fuses.
 * @package fabiomsouto\phuse
 * @author Fabio Souto <fabiomsouto@gmail.com>
 * @license MIT license
 */
class FuseBox {

    /**
     * Returns an APCu-backed fuse, which is safe to use from many processes at once.
     *
     * @param string $name
     * @param int $M
     * @param int $T
     * @param int $R
     * @param int|null $P Set it to make the fuse half-open after the restart period. See ApcuFuse.
     * @return ApcuFuse
     */
    public static function getApcuInstance($name, $M = 10, $T = 100, $R = 1000, $P = null) {
        return new ApcuFuse($name, $M, $T, $R, $P);
    }

    /**
     * Returns an APC-backed fuse, which might lose data if used from many processes at once.
     * Prefer getApcuInstance().
     *
     * @param string $name
     * @param int $M
     * @param int $T
     * @param int $R
     * @return UnsafeAPCFuse
     * @internal param string $strategy The fuse strategy
     */
    public static function getUnsafeApcInstance($name, $M = 10, $T = 100, $R = 1000) {
        return new UnsafeAPCFuse($name, $M, $T, $R);
    }
}
