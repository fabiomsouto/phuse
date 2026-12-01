<?php

namespace fabiomsouto\phuse;

/**
 * ApcuFuse
 * This APCu-backed fuse is safe to use from many processes at once: it only changes its state through atomic APCu
 * operations. Concurrent melts are all counted, and exactly one process blows or restarts the fuse, and notifies its
 * observers.
 *
 * By default, the fuse is ok again after the restart period. With the P setting, it's half-open instead: it lets a single
 * call through, the probe, and only restarts once that call reports that it worked, with heal().
 *
 * The fuse is shared by the processes (and threads) that share the APCu memory, so its name must be unique among them.
 * For example, all the pools of a PHP-FPM master share their memory, but the PHP processes started by mod_fcgid do not.
 *
 * @package fabiomsouto\phuse
 * @author Fabio Souto <fabiomsouto@gmail.com>
 * @license MIT license
 */
class ApcuFuse implements Fuse
{
    use FuseTrait;

    // holds a single integer, so that it can be swapped atomically. if positive, the fuse is blown until that time (in
    // ms), and half-open after it. otherwise, the fuse is ok, and melts before the negated time don't count, as it
    // restarted then.
    private $stateKey;
    // counts all the melts
    private $counterKey;
    // hold the times of the last M + 1 melts, which is as many as it takes to blow the fuse
    private $meltKeys = [];
    // how long a probe has to report back, or null if the fuse is never half-open
    private $P;
    // the state that this instance set when it became the probe, or null if it isn't the probe
    private $probe;

    /**
     * ApcuFuse constructor.
     *
     * @param string $name The fuse name, unique among the processes that share the APCu memory
     * @param int $M The number of melts the fuse tolerates in the time interval. It blows on the next one
     * @param int $T The time interval, in ms
     * @param int $R The time the fuse stays blown, in ms
     * @param int|null $P The time a probe has to report back, in ms, or null if the fuse shouldn't be half-open
     * @throws \InvalidArgumentException if M or R are negative, or T or P aren't positive
     */
    public function __construct(string $name, int $M, int $T, int $R, ?int $P = null)
    {
        if ($M < 0 || $T <= 0 || $R < 0) {
            throw new \InvalidArgumentException("M and R can't be negative, and T must be positive: M=$M, T=$T, R=$R");
        }
        if ($P !== null && $P <= 0) {
            throw new \InvalidArgumentException("P must be positive: P=$P");
        }

        $this->configure($name, $M, $T, $R);
        $this->P = $P;
        $this->stateKey = "phuse:$name:state";
        $this->counterKey = "phuse:$name:counter";
        for ($i = 0; $i <= $M; $i++) {
            $this->meltKeys[] = "phuse:$name:melt:$i";
        }
    }

    /**
     * Get the time (in ms) a probe has to report back, or null if the fuse is never half-open.
     * If it doesn't report back, another call becomes the probe.
     * @return integer|null
     */
    public function getP()
    {
        return $this->P;
    }

    /**
     * Request the fuse to melt.
     * If this is the probe of a half-open fuse, the fuse stays blown for another restart period. Otherwise, melting a
     * blown fuse has no effect: it neither delays the restart nor notifies the observers again.
     * @return void
     */
    public function melt()
    {
        if ($this->report($this->currentTimeMS() + $this->R)) {
            return;
        }

        // blown() also restarts the fuse if the restart period is over, so that this melt counts towards a new window.
        // but don't use it if the fuse can be half-open, as this would become the probe.
        if ($this->P === null ? $this->blown() : $this->fetchState() > 0) {
            return;
        }

        // each melt gets its own slot, so concurrent melts don't overwrite each other
        $now = $this->currentTimeMS();
        $slot = (int) apcu_inc($this->counterKey) % count($this->meltKeys);
        apcu_store($this->meltKeys[$slot], $now);

        // the order matters: by checking after storing, whoever stores last sees all the melts. by reading the state
        // before the melts, we can't blow the fuse if it changed in the meantime.
        apcu_add($this->stateKey, 0);
        $state = $this->fetchState();
        if ($state > 0) {
            return;
        }

        // all the slots have to be within the time interval, i.e. M + 1 melts
        $melts = apcu_fetch($this->meltKeys) ?: [];
        foreach ($this->meltKeys as $key) {
            $ts = $melts[$key] ?? null;
            if ($ts === null || $now - $ts >= $this->T || $ts < -$state) {
                return;
            }
        }

        // boom. unless another process was faster.
        if (apcu_cas($this->stateKey, $state, $now + $this->R)) {
            $this->notify();
        }
    }

    /**
     * Report that a call worked.
     * If this is the probe of a half-open fuse, it restarts the fuse. Otherwise, it has no effect.
     * @return void
     */
    public function heal()
    {
        if ($this->report(-$this->currentTimeMS())) {
            $this->notify();
        }
    }

    /**
     * Is this fuse blown?
     * A half-open fuse is only ok for the probe, and whoever asks first becomes the probe. So, only ask if you're about to
     * make a call, and report back with heal() or melt() on the same instance.
     * @return bool
     */
    public function blown()
    {
        $state = $this->fetchState();
        if ($state <= 0) {
            return false;
        }

        $now = $this->currentTimeMS();
        if ($now <= $state) {
            return $state !== $this->probe;
        }

        // the restart period is over, or a probe didn't report back, so become the probe, unless another process was
        // faster. the fuse is blown for everyone else in the meantime.
        if ($this->P !== null) {
            $probe = $now + $this->P;
            if (apcu_cas($this->stateKey, $state, $probe)) {
                $this->probe = $probe;
                return false;
            }

            return $this->fetchState() > 0;
        }

        // the restart period is over, so restart the fuse, unless another process was faster.
        if (apcu_cas($this->stateKey, $state, -$now)) {
            $this->notify();
            return false;
        }

        // the other process restarted the fuse, but it might have blown again since.
        return $this->fetchState() > 0;
    }

    /**
     * Change the state of the fuse if this is the probe, unless it took too long and another process is the probe now.
     * @param $state
     * @return bool Whether the state changed
     */
    private function report($state)
    {
        if ($this->probe === null) {
            return false;
        }

        $probe = $this->probe;
        $this->probe = null;
        return apcu_cas($this->stateKey, $probe, $state);
    }

    /**
     * Fetch the fuse state from APCu.
     * @return int
     */
    private function fetchState()
    {
        $state = apcu_fetch($this->stateKey);
        return is_int($state) ? $state : 0;
    }
}
