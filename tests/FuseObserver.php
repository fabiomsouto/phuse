<?php

namespace fabiomsouto\phuse;

use SplObserver;
use SplSubject;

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
