<?php

/*
 * Measures the fuses, and prints the results as JSON. It needs the APCu, pcntl and posix extensions:
 *
 *   php -d apc.enable_cli=1 -d apc.shm_size=256M benchmarks/bench.php > benchmarks/results.json
 *
 * To run some of them, name them: benchmarks/bench.php outage
 */

namespace fabiomsouto\phuse;

// shadows the native function for the fuses, so that a benchmark can control the clock
function microtime($asFloat = false)
{
    return $GLOBALS['nowMS'] === null ? \microtime($asFloat) : $GLOBALS['nowMS'] / 1000;
}

$nowMS = null;

foreach (['Fuse', 'FuseTrait', 'ApcuFuse', 'UnsafeAPCFuse'] as $class) {
    require __DIR__ . "/../src/$class.php";
}

const FUSES = ['ApcuFuse' => ApcuFuse::class, 'UnsafeAPCFuse' => UnsafeAPCFuse::class];
const LONG = 3600000;

function median(array $values)
{
    sort($values);
    return $values[intdiv(count($values), 2)];
}

function waitUntil($time)
{
    while (\microtime(true) < $time);
}

// runs the callback in some processes that share the APCu memory, and returns what each of them returned
function inProcesses($count, callable $callback)
{
    $files = [];
    $pids = [];
    for ($i = 0; $i < $count; $i++) {
        $files[$i] = tempnam(sys_get_temp_dir(), 'phuse');
        $pids[$i] = pcntl_fork();
        if ($pids[$i] === 0) {
            mt_srand(getmypid());
            file_put_contents($files[$i], json_encode($callback($i)));
            posix_kill(posix_getpid(), SIGKILL);
        }
    }
    $results = [];
    foreach ($pids as $i => $pid) {
        pcntl_waitpid($pid, $status);
        $results[$i] = json_decode(file_get_contents($files[$i]), true);
        unlink($files[$i]);
    }
    return $results;
}

// how long a fixed amount of work takes, in milliseconds. it only depends on the speed of the CPU.
function reference()
{
    $times = [];
    for ($round = 0; $round < 5; $round++) {
        $start = hrtime(true);
        for ($i = 0, $x = 0; $i < 2000000; $i++) {
            $x = ($x * 31 + $i) % 1000003;
        }
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    return round(median($times), 2);
}

// CPUs might only reach their full speed after a while, so keep them busy until it's stable for some seconds
function warmUp()
{
    $times = [];
    $start = \microtime(true);
    do {
        $times[] = reference();
        $recent = array_slice($times, -30);
        $stable = count($recent) === 30 && max($recent) < 1.05 * min($times);
    } while (\microtime(true) < $start + 60 && (!$stable || \microtime(true) < $start + 15));
    if (!$stable) {
        fwrite(STDERR, "The CPU speed isn't stable, so don't rely on these results\n");
    }
}

// the median time of a call, in microseconds, over some rounds
function time_per_call(callable $round, $calls, $rounds = 15)
{
    $times = [];
    for ($i = 0; $i < $rounds; $i++) {
        $times[] = $round() / $calls / 1000;
    }
    return round(median($times), 3);
}

// what a call costs to a single process
function cost()
{
    $results = [];
    foreach (FUSES as $name => $class) {
        $check = function ($fuse) {
            return time_per_call(function () use ($fuse) {
                $start = hrtime(true);
                for ($i = 0; $i < 100000; $i++) {
                    $fuse->ok();
                }
                return hrtime(true) - $start;
            }, 100000);
        };

        apcu_clear_cache();
        $good = new $class('good', 10, 100, LONG);
        $good->melt();
        $blown = new $class('blown', 0, 100, LONG);
        $blown->melt();
        $results[$name] = [
            'ok() on a good fuse' => $check($good),
            'ok() on a blown fuse' => $check($blown),
            'melt() on a good fuse' => melt_cost($class, 10),
            'melt() on a blown fuse' => time_per_call(function () use ($blown) {
                $start = hrtime(true);
                for ($i = 0; $i < 100000; $i++) {
                    $blown->melt();
                }
                return hrtime(true) - $start;
            }, 100000),
        ];
    }
    return $results;
}

// what a melt costs to a fuse that has M melts in its window, i.e. as many as it tolerates. the melts are a second apart,
// so each one pushes the oldest out of the window, and the fuse never blows.
function melt_cost($class, $M)
{
    apcu_clear_cache();
    $GLOBALS['nowMS'] = 1000000000;
    $fuse = new $class('melt', $M, $M * 1000, LONG);
    $melt = function ($calls) use ($fuse) {
        $start = hrtime(true);
        for ($i = 0; $i < $calls; $i++) {
            $GLOBALS['nowMS'] += 1000;
            $fuse->melt();
        }
        return hrtime(true) - $start;
    };

    $calls = max(200, intdiv(50000, $M));
    $melt(2 * $M + $calls);
    $time = time_per_call(function () use ($melt, $calls) {
        return $melt($calls);
    }, $calls);
    if ($fuse->blown()) {
        throw new \LogicException('The fuse blew, so this measured something else');
    }
    $GLOBALS['nowMS'] = null;
    return $time;
}

function melt_cost_by_M()
{
    $results = [];
    foreach (FUSES as $name => $class) {
        foreach ([1, 10, 100, 1000] as $M) {
            $results[$name][$M] = melt_cost($class, $M);
        }
    }
    return $results;
}

// what ok() costs when many processes do nothing but call it on the same fuse
function contention()
{
    $results = [];
    foreach (FUSES as $name => $class) {
        foreach ([1, 2, 4, 6, 8, 10, 12] as $processes) {
            $rounds = [];
            for ($round = 0; $round < 5; $round++) {
                apcu_clear_cache();
                (new $class('contention', 10, 100, LONG))->melt();
                $start = \microtime(true) + 0.1;
                $calls = inProcesses($processes, function () use ($class, $start) {
                    $fuse = new $class('contention', 10, 100, LONG);
                    waitUntil($start);
                    for ($calls = 0; \microtime(true) < $start + 0.4; $calls += 100) {
                        for ($i = 0; $i < 100; $i++) {
                            $fuse->ok();
                        }
                    }
                    return $calls;
                });
                // in microseconds per call, as seen by each process
                $rounds[] = 400000 / (array_sum($calls) / $processes);
            }
            $results[$name][$processes] = round(median($rounds), 2);
        }
    }
    return $results;
}

// how often 12 melts blow a fuse that tolerates 10, when each comes from a different process
function burst()
{
    $results = [];
    foreach (FUSES as $name => $class) {
        foreach (['same instant' => 0, '10 µs' => 10, '100 µs' => 100, '1 ms' => 1000, '10 ms' => 10000, '50 ms' => 50000] as $label => $spread) {
            apcu_clear_cache();
            $rounds = $spread >= 10000 ? 200 : 500;
            $slot = max(0.004, $spread / 1e6 * 1.5 + 0.002);
            $start = \microtime(true) + 0.3;
            inProcesses(12, function () use ($class, $rounds, $slot, $start, $spread) {
                for ($round = 0; $round < $rounds; $round++) {
                    $fuse = new $class("burst$round", 10, 2000, LONG);
                    $fuse->ok();
                    waitUntil($start + $round * $slot + mt_rand() / mt_getrandmax() * $spread / 1e6);
                    $fuse->melt();
                }
            });
            $blown = 0;
            for ($round = 0; $round < $rounds; $round++) {
                $blown += (new $class("burst$round", 10, 2000, LONG))->blown();
            }
            $results[$name][$label] = round(100 * $blown / $rounds, 1);
        }
    }
    return $results;
}

// simulates 8 workers that get 400 requests per second, and call a dependency that is down for a while. requests arrive
// at a fixed rate, so they queue when the workers are busy. returns the 95th percentile of the response times over time.
function outage()
{
    $workers = 8;
    $rate = 400;
    $healthy = 0.005;
    $timeout = 0.25;
    list($from, $to, $end) = [2, 5, 10];
    $results = ['from' => $from, 'to' => $to];

    foreach (['No fuse' => null, 'ApcuFuse' => [3, 1000, 1000], 'ApcuFuse, half-open' => [3, 1000, 1000, 500]] as $name => $settings) {
        apcu_clear_cache();
        $start = \microtime(true) + 0.3;
        $responses = inProcesses($workers, function ($worker) use ($workers, $rate, $healthy, $timeout, $from, $to, $end, $start, $settings) {
            $fuse = $settings === null ? null : new ApcuFuse('outage', ...$settings);
            $responses = [];
            for ($i = $worker; $i < $rate * $end; $i += $workers) {
                $arrival = $start + $i / $rate;
                usleep((int) max(0, ($arrival - \microtime(true)) * 1e6));
                $called = $fuse === null || $fuse->ok();
                if ($called) {
                    $now = \microtime(true) - $start;
                    $down = $now >= $from && $now < $to;
                    usleep((int) (1e6 * ($down ? $timeout : $healthy)));
                    if ($fuse !== null) {
                        $down ? $fuse->melt() : $fuse->heal();
                    }
                }
                $responses[] = [$arrival - $start, (\microtime(true) - $arrival) * 1000, $called];
            }
            return $responses;
        });

        $buckets = [];
        foreach (array_merge(...$responses) as list($arrival, $ms)) {
            $buckets[(int) floor($arrival * 10 + 1e-6)][] = $ms;
        }
        ksort($buckets);
        foreach ($buckets as $bucket => $times) {
            sort($times);
            $results['p95'][$name][(string) ($bucket / 10)] = round($times[(int) floor(0.95 * (count($times) - 1))], 1);
        }
        $all = array_merge(...$responses);
        $slow = array_filter($all, function ($response) {
            return $response[1] > 100;
        });
        $results['summary'][$name] = [
            'requests' => count($all),
            'slower than 100 ms' => count($slow),
            'worst (ms)' => round(max(array_column($all, 1))),
            'without calling the dependency' => count($all) - array_sum(array_column($all, 2)),
            'recovered after (s)' => recovery($all, $to),
        ];
    }
    return $results;
}

// how long after the outage the last slow request arrived
function recovery(array $responses, $to)
{
    $last = $to;
    foreach ($responses as list($arrival, $ms)) {
        if ($ms > 100) {
            $last = max($last, $arrival);
        }
    }
    return round($last - $to, 1);
}

if (!function_exists('apcu_enabled') || !apcu_enabled()) {
    fwrite(STDERR, "Enable APCu with -d apc.enable_cli=1\n");
    exit(1);
}

$results = ['environment' => ['PHP' => PHP_VERSION, 'APCu' => phpversion('apcu'), 'cores' => (int) shell_exec('nproc')]];
warmUp();
foreach (array_slice($argv, 1) ?: ['cost', 'melt_cost_by_M', 'contention', 'burst', 'outage'] as $benchmark) {
    $reference = reference();
    $results[$benchmark] = (__NAMESPACE__ . '\\' . $benchmark)();
    $results['reference'][$benchmark] = [$reference, reference()];
    fwrite(STDERR, "$benchmark: the reference took $reference ms before, and {$results['reference'][$benchmark][1]} ms after\n");
}
echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
