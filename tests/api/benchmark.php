<?php

declare(strict_types=1);

/**
 * Standalone Hati API transport benchmark.
 * Run from the repository root: php tests/api/benchmark.php
 * Optional: --iterations=1000 --rounds=6
 * Measures execution and response serialization, not network or database latency.
 */

use Hati\API\HatiAPI;
use Hati\API\HatiAPIHandler;
use Hati\API\Response;
use Hati\Trunk;

if (PHP_SAPI !== 'cli') exit(1);

$root = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($root): void {
	if (!str_starts_with($class, 'Hati\\')) return;
	$file = $root . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php';
	if (is_file($file)) require_once $file;
});

final readonly class BenchmarkContext
{
	public function __construct(public int $userID) {}
}

final class BenchmarkAPI extends HatiAPI
{
	public static array $records = [];

	public function authenticate(string $method, Response $res): void
	{
		if (!$this->context() instanceof BenchmarkContext) {
			Trunk::http401('Login required', 'AUTH_REQUIRED');
		}
	}

	public function get(Response $res): void
	{
		$res->add('records', self::$records);
		$res->add('user_id', $this->context()->userID);
		$res->reply();
	}
}

function makeRecords(int $count): array
{
	$records = [];
	for ($i = 1; $i <= $count; $i++) {
		$records[] = [
			'id' => $i,
			'name' => 'Lesson ' . $i . ' — বাংলা',
			'description' => 'Example lesson content for the transport benchmark.',
			'url' => 'https://example.test/lesson/' . $i,
			'completed' => $i % 2 === 0,
			'progress' => $i % 101,
			'category' => ['id' => 1, 'name' => 'Mathematics'],
			'updated_at' => null
		];
	}
	return $records;
}

function median(array $values): float
{
	sort($values, SORT_NUMERIC);
	$n = count($values);
	$mid = intdiv($n, 2);
	return $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
}

function measure(callable $operation, int $iterations, array $expected): float
{
	$start = hrtime(true);
	for ($i = 0; $i < $iterations; $i++) {
		$result = $operation();
	}
	$elapsed = hrtime(true) - $start;

	if ($result !== $expected) {
		throw new RuntimeException('Benchmark response differs from expected response');
	}

	return $elapsed / $iterations / 1000; // microseconds per invocation
}

$options = getopt('', ['iterations:', 'rounds:']);
$iterations = filter_var($options['iterations'] ?? 500, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$rounds = filter_var($options['rounds'] ?? 6, FILTER_VALIDATE_INT, ['options' => ['min_range' => 3]]);
if ($iterations === false || $rounds === false) {
	fwrite(STDERR, "Use positive --iterations and --rounds of at least 3.\n");
	exit(1);
}

$handler = new HatiAPIHandler(false, Response::CAST_DEFAULT);
$handler->register([
	'path' => 'benchmark',
	'handler' => BenchmarkAPI::class,
	'method' => ['GET']
]);

$context = new BenchmarkContext(101);
$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
$request = ['method' => 'GET', 'api' => 'benchmark'];

$native = static fn(): array => $handler->call('GET', 'benchmark', context: $context);
$operations = [
	'Native internal' => $native,
	'JSON round-trip' => static function () use ($native, $flags): array {
		$result = $native();
		$result['body'] = json_decode(json_encode($result['body'], $flags), true, 512, JSON_THROW_ON_ERROR);
		return $result;
	},
	'HTTP handler' => static function () use ($handler, $request, $context): array {
		$result = $handler->handleHttp($request, context: $context);
		$result['body'] = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
		return $result;
	}
];

printf("Hati API benchmark | PHP %s | %s\n", PHP_VERSION, PHP_OS_FAMILY);
printf("Iterations/round: %d | Rounds: %d | Warm-up: 30 per approach and size\n", $iterations, $rounds);
printf("OPcache CLI: %s | JIT: %s\n", ini_get('opcache.enable_cli') ?: '0', ini_get('opcache.jit') ?: 'off');
echo "Same API/context; prebuilt data; default response casting; no DB or network.\n";

foreach ([10, 100, 1000] as $count) {
	BenchmarkAPI::$records = makeRecords($count);
	$expected = $native();
	if ($expected['code'] !== 200 || $expected['body']['records'] !== BenchmarkAPI::$records || $expected['body']['user_id'] !== 101) {
		throw new RuntimeException('Unexpected benchmark API response');
	}

	$bytes = strlen(json_encode($expected['body'], $flags));
	$names = array_keys($operations);
	$samples = [];
	foreach ($operations as $name => $operation) {
		if ($operation() !== $expected) throw new RuntimeException('Response mismatch: ' . $name);
		measure($operation, 30, $expected);
		$samples[$name] = [];
	}

	// Rotate the execution order between rounds to reduce order bias.
	for ($round = 0; $round < $rounds; $round++) {
		for ($offset = 0; $offset < count($names); $offset++) {
			$name = $names[($round + $offset) % count($names)];
			$samples[$name][] = measure($operations[$name], $iterations, $expected);
		}
	}

	$nativeMedian = median($samples['Native internal']);
	printf("\n%d records | JSON body: %s bytes\n", $count, number_format($bytes));
	printf("%-20s %12s %12s %12s %12s\n", 'Approach', 'Median us/op', 'Min us/op', 'Ops/sec', 'Time/native');
	foreach ($samples as $name => $times) {
		$time = median($times);
		printf("%-20s %12.2f %12.2f %12s %11.2fx\n", $name, $time, min($times), number_format(1000000 / $time, 0), $time / $nativeMedian);
	}
	foreach (['JSON round-trip', 'HTTP handler'] as $name) {
		$baseline = median($samples[$name]);
		printf("Native vs %s: %.1f%% less time per invocation (%.2fx speedup)\n", $name, 100 * (1 - $nativeMedian / $baseline), $baseline / $nativeMedian);
	}
}

echo "\nBenchmark completed; response equivalence verified.\n";
