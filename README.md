# Phuse - A no-frills fuse implementation for PHP
This library implements fuses for PHP. Right now it offers an APC-backed unsafe fuse.
It is greatly inspired by [jlouis](https://github.com/jlouis)' implementation of fuses in erlang, which you can find [here](https://github.com/jlouis/fuse).

[![Tests](https://github.com/fabiomsouto/phuse/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/fabiomsouto/phuse/actions/workflows/tests.yml)

## Installation

Installation is as simple as running

```bash
$ composer require fabiomsouto/phuse
```

You need PHP 7.1 or later, and the [APCu](https://www.php.net/manual/en/book.apcu.php) extension for the APC-backed fuse.
PHP 8.6 needs an APCu version later than 5.1.28.
Keep in mind that APCu is disabled by default on the command line. If it's installed but disabled, the fuse can't store
its state, so it never blows. To use fuses in CLI scripts, set `apc.enable_cli=1` in your php.ini.

## Changelog

This project follows [semantic versioning](http://semver.org).

### 2.1.0
[Fixed]
- Melting a blown fuse no longer delays its restart, nor notifies the observers again. Under sustained failures, the fuse
could stay blown forever.
- A fuse that was blowing could be restarted right away, if another process checked it at the same time.
- A melt that happens after the restart period, but before the fuse is checked, now counts towards the new window.
- Observers are no longer skipped when another observer detaches itself, or triggers a notification, during an update.
- Deprecation notices in PHP 8.5.
- Documentation: a fuse tolerates `$M` melts, and blows on the next one. `melt()` doesn't return a value.

[Changed]
- The minimum PHP version is now declared in composer.json. It is 7.1, which the code already needed since 2.0.0.
- Suggest the APCu extension instead of APC.
- The unit tests run on PHP 7.1 to 8.6, using GitHub Actions instead of Travis.

### 2.0.0
[Changed] 
- Added the return types to class methods that override SplSubject methods to avoid E_DEPRECATED notices in php8.1, as the method signatures need to be equal to be considered compatible.

### 1.1.0
[Added]
- Compatibility with PHP7

[Changed]
- Improve phpdocs

### 1.0.1
[Added]
- Unit test for attaching/dettaching observers.
- Unit test for getters
- This makes us have 100% unit test coverage for the only fuse we offer at the moment :)

[Changed]
- Internally, the observers are now stored in an SplObjectStorage object.

### 1.0.0
[Added]
- A Fuse is now an SplSubject too. This way you can attach SplObserver instances to it, and get notified when the fuse melts or restarts.
- Added a phpunit.xml specification, so you can run the unit tests in a breeze.

[Changed]
- A couple of links in the README.md weren't working, fixed those.
- Added some assertions to some unit tests, for extra safety.

### 0.0.1
[Added]
- UnsafeAPCFuse implementation: an asynchronous fuse, that relies on APC to store state.
- FuseBox, a Factory to generate fuses
- Basic unit tests

## What is a fuse?
A fuse is a component that short-circuits internally after melting, similarly to a real life fuse.

## What can it do for me?
A fuse can help your application be more reliable when it needs to communicate with external systems. Let's say that
your application A communicates with an application B. If B starts timing out, or throwing errors, how would your application
behave? Specifically in the case of PHP, if you have a REST service, and it needs to synchronously hit an external endpoint,
latencies in the external service will cause your own service to have increased latencies, locking up your workers, etc.
A fuse can sit in between. Whenever you detect a fault, you *melt* your fuse. After a number of melts, the fuse *blows*,
and it will not contact your service for a while, breaking this dependency chain. Your service can then fail a lot faster,
or react accordingly (by contacting a backup service for example).

## How do I use a fuse (tutorial)?
Easy peasy. Start by instantiating a fuse:
```php
$M = 10;
$T = 100;
$R = 1000;
$fuse = FuseBox::getUnsafeApcInstance("database", $M, $T, $R);
```
This will setup a fuse, named `database`. `$M` is the number of melts the fuse can withstand. `$T` is the
time interval during which these melts can occur. So in this case, the fuse tolerates 10 melts in 100ms, and the 11th one
blows it. After the fuse blows, it will only restart after `$R` ms, in this case 1000ms. Melting a blown fuse has no effect.

After your fuse is setup, your app can ask about its state:
```php
$M = 10;
$T = 100;
$R = 1000;
$fuse = FuseBox::getUnsafeApcInstance("database", $M, $T, $R);
if ($fuse->ok()) {
    // do whatever
}
```

This is the happy situation. But now let's say that you're doing a POST to some endpoint, and it errors out:
```php
$M = 10;
$T = 100;
$R = 1000;
$fuse = FuseBox::getUnsafeApcInstance("database", $M, $T, $R);

...

try {
   $result = $curl->post($url, $data);
}
catch (Exception $e) {
    $fuse->melt();
}
```
You're signaling the fuse that something's wrong. If the fuse melts too many times in a certain time frame, it blows, and
stays that way until it cools down.

## How do I monitor the fuses?
Every fuse that inherits from the Fuse interface is also an SplSubject. As such, you can create a SplObserver and register
it along the fuse. Each time the fuse blows or restarts, the Observer will be notified:

```php
class AFuseObserver implements SplObserver {
    public function update(SplSubject $subject): void
    {
        $blown = $subject->blown();
        echo "This fuse is now ";
        echo $blown? "blown\n" : "not blown\n";
    }
}

...

$M = 10;
$T = 100;
$R = 1000;
$fuse = FuseBox::getUnsafeApcInstance("database", $M, $T, $R);
$observer = new AFuseObserver();
$fuse->attach($observer);

// when the fuse melts you will see something in your terminal
$fuse->melt();
// outputs "This fuse is now blown" when the threshold is reached

...
// after 1000ms...
$fuse->ok();
// outputs "This fuse is now not blown" when the restart period ends
```

Keep in mind, notifying observers can take a long time. As such, keep the update call lean and make sure you're not registering
a lot of observers in each fuse, as notifying all of them is an O(n) operation.

## Performance
This will be available soon.

## Tests
Some PHPUnit tests are provided. To run them, you need APCu enabled on the command line (on PHP 7.1 and 7.2, use
`composer update`, as the lock file is for later versions):

```bash
$ composer install
$ php -d apc.enable_cli=1 vendor/bin/phpunit
```

If you want to contribute, make sure to provide unit tests for your contributions.
