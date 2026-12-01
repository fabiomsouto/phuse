<?php

namespace fabiomsouto\phuse;

/**
 * UnsafeAPCFuse
 * This APC-backed fuse works in an unsafe fashion: each access to APC is atomic, but a sequence of them is not.
 * This means that PHP processes running in parallel might overwrite values of other processes:
 *  - Melts that happen at the same time might be lost, so the fuse might not blow on a burst of failures. Steady
 *    failures still blow it, after a few more melts.
 *  - A process that is restarting the fuse might undo a newer blow.
 *  - More than one process might notify its observers of the same blow or restart.
 *
 * Prefer ApcuFuse, which doesn't have these problems. These fuses don't share their state.
 *
 * @package fabiomsouto\phuse
 * @author Fabio Souto <fabiomsouto@gmail.com>
 * @license MIT license
 */
class UnsafeAPCFuse implements Fuse
{
    use FuseTrait;

    /**
     * UnsafeAPCFuse constructor.
     *
     * @param $name
     * @param $M
     * @param $T
     * @param $R
     */
    public function __construct($name, $M, $T, $R)
    {
        $this->configure($name, $M, $T, $R);
    }

    /**
     * Request the fuse to melt.
     * Melting a blown fuse has no effect: it neither delays the restart nor notifies the observers again.
     * @return void
     */
    public function melt()
    {
        // this also restarts the fuse if the restart period is over, so that this melt counts towards a new window.
        if ($this->blown()) {
            return;
        }

        $now = $this->currentTimeMS();
        $melts = $this->getMeltHistory($this->name);
        $melts[] = $now;
        $newMelts = $this->trimHistory($now, $melts, $this->T);
        $this->saveMeltHistory($this->name, $newMelts);

        // did the fuse blow? the new melt history only contains melts within the time frame so,
        // we can just count them.
        $intensity = count($newMelts);
        if ($intensity > $this->M) {
            // boom.
            $this->meltFuse($this->name, $this->R);
            $this->notify();
        }
    }

    /**
     * Is this fuse blown?
     * @return bool
     */
    public function blown()
    {
        $key = "{$this->name}-state";
        $blown = apcu_fetch($key) === 'blown';

        // is this fuse blown? if so, let's do some checks.
        if ($blown) {
            $restart_time = apcu_fetch("{$this->name}-restart");
            if ($restart_time < $this->currentTimeMS()) {
                $this->enableFuse($this->name);
                $blown = false;
                $this->notify();
            }
        }

        return $blown;
    }

    /**
     * Fetch the fuse melt history from APC.
     * @param $name
     * @return array
     */
    private function getMeltHistory($name) {
        $key = "$name-melt-history";
        return apcu_fetch($key) ?: [];
    }

    /**
     * Save the fuse melt history in APC.
     * @param $name
     * @param $melts
     * @return array|bool
     */
    private function saveMeltHistory($name, $melts) {
        $key = "$name-melt-history";
        return apcu_store($key, $melts);
    }

    /**
     * Delete the fuse melt history in APC.
     * @param $name
     * @return array|bool
     */
    private function deleteMeltHistory($name) {
        $key = "$name-melt-history";
        return apcu_delete($key);
    }

    /**
     * Trim the melt history. It will only contain melt events
     * that fit within the time window $T counting from $now.
     * @param $now
     * @param $history
     * @param $T
     * @return array An array containing the timestamps, in milliseconds, for each melt event.
     */
    private function trimHistory($now, $history, $T) {
        $newHistory = [];
        foreach ($history as $ts) {
            if ($now - $ts < $T) {
                $newHistory[] = $ts;
            }
        }
        return $newHistory;
    }

    /**
     * Melt this fuse NOW.
     * @param $name
     * @param $restart
     */
    private function meltFuse($name, $restart) {
        // the restart time must be in place before the state changes. otherwise, another process could see
        // a blown fuse without a restart time, and restart it right away.
        apcu_store("$name-restart", $this->currentTimeMS() + $restart);
        apcu_store("$name-state", "blown");
    }

    /**
     * Enable this fuse NOW.
     * @param $name
     */
    private function enableFuse($name) {
        apcu_store("$name-state", "ok");
        apcu_delete("$name-restart");
        $this->deleteMeltHistory($name);
    }
}
