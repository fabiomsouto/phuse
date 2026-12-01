<?php

namespace fabiomsouto\phuse;

use SplObserver;

/**
 * The configuration and the observers of a fuse.
 * Every member is copied into the class that uses it, so private members stay private to each fuse.
 *
 * @internal
 * @package fabiomsouto\phuse
 * @author Fabio Souto <fabiomsouto@gmail.com>
 * @license MIT license
 */
trait FuseTrait
{
    // fuse name, from which we'll build our APC keys
    private $name;
    // number of melts allowed
    private $M;
    // time interval
    private $T;
    // restart interval
    private $R;
    // observers that are interested in the fuse events
    private $observers;

    /**
     * Return this fuse's name.
     * @return string
     */
    public function getName()
    {
        return $this->name;
    }

    /**
     * Get the maximum number of melts this fuse should tolerate per time-interval.
     * The fuse blows on the next melt, i.e. melt number M + 1.
     * @return integer
     */
    public function getM()
    {
        return $this->M;
    }

    /**
     * Get the time interval (in ms) during which this fuse tolerates, at maximum, the configured melts.
     * @return integer
     */
    public function getT()
    {
        return $this->T;
    }

    /**
     * Get the annealing time (in ms) for the fuse.
     * The fuse will stay in a blown state for at least this time period, then recover at the next check.
     * @return integer
     */
    public function getR()
    {
        return $this->R;
    }

    /**
     * Is this fuse OK?
     * @return bool
     */
    public function ok()
    {
        return !$this->blown();
    }

    /**
     * Attach an SplObserver
     * @link http://php.net/manual/en/splsubject.attach.php
     * @param SplObserver $observer <p>
     * The <b>SplObserver</b> to attach.
     * </p>
     * @return void
     * @since 5.1.0
     */
    public function attach(SplObserver $observer): void
    {
        $this->observers[$observer] = null;
    }

    /**
     * Detach an observer
     * @link http://php.net/manual/en/splsubject.detach.php
     * @param SplObserver $observer <p>
     * The <b>SplObserver</b> to detach.
     * </p>
     * @return void
     * @since 5.1.0
     */
    public function detach(SplObserver $observer): void
    {
        unset($this->observers[$observer]);
    }

    /**
     * Notify all the observers
     * @link http://php.net/manual/en/splsubject.notify.php
     * @return void
     * @since 5.1.0
     */
    public function notify(): void
    {
        // SplObjectStorage has a single internal cursor, so iterate over a copy. otherwise, observers would be skipped
        // when one of them detaches itself, or triggers another notification.
        foreach (iterator_to_array($this->observers, false) as $observer) {
            $observer->update($this);
        }
    }

    /**
     * Set the configuration of this fuse. Call this from the constructor.
     * @param $name
     * @param $M
     * @param $T
     * @param $R
     */
    private function configure($name, $M, $T, $R)
    {
        $this->name = $name;
        $this->M = $M;
        $this->T = $T;
        $this->R = $R;
        $this->observers = new \SplObjectStorage();
    }

    /**
     * Return the current time in milliseconds.
     * @return integer
     */
    private function currentTimeMS()
    {
        return (int) round(microtime(true) * 1000);
    }
}
