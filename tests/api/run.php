<?php

declare(strict_types=1);

/**
 * Standalone Hati API regression suite.
 * From repository root: php tests/api/run.php [--http]
 * --http additionally starts a temporary loopback PHP HTTP server.
 */

use Hati\API\HatiAPI;
use Hati\API\HatiAPIHandler;
use Hati\API\Response;
use Hati\Trunk;

if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) exit(1);

$root = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($root): void {
	if (!str_starts_with($class, 'Hati\\')) return;
	$file = $root . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php';
	if (is_file($file)) require_once $file;
});

final readonly class TestContext
{
	public function __construct(public int $userID) {}
}

class ProbeAPI extends HatiAPI
{
	public static int $initCount = 0;
	public static array $trace = [];

	public function init(): void
	{
		self::$initCount++;
		self::$trace = ['init'];
	}

	public function publicMethod(): void
	{
		self::$trace[] = 'publicMethod';
		$this->openAccess('public-info');
	}

	public function authenticate(string $method, Response $res): void
	{
		self::$trace[] = 'authenticate:' . $method;
		if (!$this->context() instanceof TestContext) {
			Trunk::http401('Login required', 'AUTH_REQUIRED');
		}
	}

	private function respond(Response $res, string $target): void
	{
		self::$trace[] = 'execute:' . $target;
		$context = $this->context();
		$res->addFromMap([
			'target' => $target,
			'method' => $this->requestMethod(),
			'params' => $this->queryParams(),
			'args' => $this->args(),
			'header' => $this->header('x-probe'),
			'cookie' => $this->cookie('probe'),
			'parsed' => $this->requestBody(),
			'raw' => $this->requestBody('raw'),
			'user_id' => $context instanceof TestContext ? $context->userID : null,
			'context_id' => $context === null ? null : spl_object_id($context),
			'version' => $this->apiVersion,
			'requested_version' => $this->requestedApiVersion
		]);
		$res->reply();
	}

	public function get(Response $res): void { $this->respond($res, 'get'); }
	public function post(Response $res): void { $this->respond($res, 'post'); }
	public function put(Response $res): void { $this->respond($res, 'put'); }
	public function patch(Response $res): void { $this->respond($res, 'patch'); }
	public function delete(Response $res): void { $this->respond($res, 'delete'); }
	public function publicInfo(Response $res): void { $this->respond($res, 'publicInfo'); }
	public function privateInfo(Response $res): void { $this->respond($res, 'privateInfo'); }
}

final class VersionAPI extends ProbeAPI
{
	public function versionMap(): ?array
	{
		return [
			'1.0' => self::VERSION_RETIRED,
			'1.1' => self::VERSION_DEPRECATED,
			'2.0' => self::VERSION_ACTIVE
		];
	}
}

final class FailureAPI extends HatiAPI
{
	public function get(Response $res): void
	{
		throw new RuntimeException('fixture failure');
	}

	public function post(Response $res): void {}

	public function forbidden(Response $res): void
	{
		Trunk::http403('Denied', 'DENIED', ['X-Test' => 'error']);
	}

	public function invalidJson(Response $res): void
	{
		$res->add('invalid', INF)->reply();
	}

	public function raw(Response $res): void
	{
		throw new Trunk(httpStatusCode: 200, status: Response::SUCCESS,
			headers: ['Content-Type' => 'text/plain'], body: '0');
	}

	public function emptyRaw(Response $res): void
	{
		throw new Trunk(httpStatusCode: 200, status: Response::SUCCESS, body: '');
	}
}

final class NestedAPI extends HatiAPI
{
	public static HatiAPIHandler $handler;

	public function post(Response $res): void
	{
		$before = $this->snapshot();
		$inner = self::$handler->get('probe', context: new TestContext(202));
		$guest = self::$handler->get('probe');
		$res->addFromMap([
			'before' => $before,
			'after' => $this->snapshot(),
			'inner' => $inner,
			'guest_code' => $guest['code']
		])->reply();
	}

	private function snapshot(): array
	{
		$context = $this->context();
		return [
			'method' => $this->requestMethod(),
			'params' => $this->queryParams(),
			'header' => $this->header('X-Probe'),
			'cookie' => $this->cookie('probe'),
			'parsed' => $this->requestBody(),
			'raw' => $this->requestBody('raw'),
			'user_id' => $context instanceof TestContext ? $context->userID : null
		];
	}
}

final class SerializationProbe implements JsonSerializable
{
	public int $calls = 0;

	public function jsonSerialize(): mixed
	{
		$this->calls++;
		return ['value' => 7];
	}
}

final class SerializeAPI extends HatiAPI
{
	public function get(Response $res): void
	{
		$res->add('probe', $this->context())->reply();
	}
}

function makeHandler(bool $debug = false): HatiAPIHandler
{
	$handler = new HatiAPIHandler($debug);
	$handler->register([
		'path' => 'probe', 'handler' => ProbeAPI::class,
		'method' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
		'extension' => ['public-info', 'private-info']
	]);
	$handler->register([
		'path' => 'probe/private', 'handler' => ProbeAPI::class,
		'method' => 'GET', 'extension' => ['public-info'], 'internal_only' => true
	]);
	$handler->register([
		'path' => 'failure', 'handler' => FailureAPI::class,
		'method' => ['GET', 'POST'], 'extension' => ['forbidden', 'invalid-json', 'raw', 'empty-raw']
	]);
	$handler->register(['path' => 'nested', 'handler' => NestedAPI::class, 'method' => 'POST']);
	$handler->register(['path' => 'serialize', 'handler' => SerializeAPI::class, 'method' => 'GET']);
	NestedAPI::$handler = $handler;
	return $handler;
}

// The same file is the loopback server router in --http mode.
if (PHP_SAPI === 'cli-server') {
	$response = makeHandler()->handleHttp(context: new TestContext(101));
	http_response_code($response['code']);
	foreach ($response['headers'] as $name => $value) header($name . ': ' . $value);
	echo $response['body'];
	return;
}

$passed = 0;
$failed = 0;

function same(mixed $actual, mixed $expected): void
{
	if ($actual !== $expected) {
		throw new RuntimeException('Expected ' . var_export($expected, true) .
			'; got ' . var_export($actual, true));
	}
}

function test(string $name, callable $callback): void
{
	global $passed, $failed;
	try {
		$callback();
		$passed++;
		echo 'PASS ' . $name . PHP_EOL;
	} catch (Throwable $e) {
		$failed++;
		echo 'FAIL ' . $name . ': ' . $e->getMessage() . PHP_EOL;
	}
}

function expectTrunk(callable $callback, int $status = 500): void
{
	try {
		$callback();
	} catch (Trunk $e) {
		same($e->getHttpStatusCode(), $status);
		return;
	}
	throw new RuntimeException('Expected Trunk');
}

function http(HatiAPIHandler $handler, string $method, string $api, array $request = [], ?object $context = null): array
{
	return $handler->handleHttp(array_replace(['method' => $method, 'api' => $api], $request), $context);
}

function decoded(array $response): array
{
	same(is_string($response['body']), true);
	return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
}

function errorCode(array $response, int $status, string $code): void
{
	same($response['code'], $status);
	$body = is_string($response['body']) ? decoded($response) : $response['body'];
	same($body['response']['code'], $code);
}

$handler = makeHandler();
$a = new TestContext(101);
$b = new TestContext(202);

test('Response: native data, status, metadata, headers and cookies', static function () use ($handler): void {
	$r = $handler->run(static function (Response $res): void {
		$res->addFromMap(['name' => 'Hati', 'number' => 7, 'enabled' => true, 'empty' => null]);
		$res->addToArray('items', ['id' => 1])->addToMap('map', 'key', 'value');
		$res->addMeta('trace_id', 'abc')->httpStatus(201);
		$res->addHeader('X-Test', 'first')->addHeader('x-test', 'second');
		$res->addCookie('session', 'test', path: '/api');
		$res->reply('Created', code: 'CREATED');
	});
	same($r['code'], 201);
	same($r['body']['number'], 7);
	same($r['body']['enabled'], true);
	same($r['body']['empty'], null);
	same($r['body']['items'], [['id' => 1]]);
	same($r['body']['map'], ['key' => 'value']);
	same($r['headers']['Content-Type'], 'application/json; charset=utf-8');
	same($r['headers']['x-test'], 'second');
	same(isset($r['headers']['X-Test']), false);
	same($r['cookies'][0]['name'], 'session');
	same($r['cookies'][0]['path'], '/api');
	same($r['body']['response'], ['status' => 'SUCCESS', 'msg' => 'Created', 'code' => 'CREATED', 'trace_id' => 'abc']);
});

test('Response: toArray and direct Trunk preserve native values', static function (): void {
	$res = new Response();
	same($res->add('value', 7)->toArray()['body'], ['value' => 7]);
	$t = new Trunk(msg: 'Denied', httpStatusCode: 403, responseCode: 'DENIED');
	errorCode($t->toArray(), 403, 'DENIED');
});

test('Response: casting policies preserve protected strings', static function (): void {
	$h = new HatiAPIHandler(responseCastBehavior: Response::CAST_AUTO);
	$r = $h->run(static function (Response $res): void {
		$res->addFromMap(['number' => '42', 'phone' => '123456', 'zero' => '007', 'decimal' => '1.5']);
		$res->add('flag', 'false', Response::CAST_BOOL)->reply();
	});
	same($r['body']['number'], 42);
	same($r['body']['phone'], '123456');
	same($r['body']['zero'], '007');
	same($r['body']['decimal'], 1.5);
	same($r['body']['flag'], false);
});

test('Response: explicit CAST_NONE overrides automatic casting', static function (): void {
	$h = new HatiAPIHandler(responseCastBehavior: Response::CAST_AUTO);
	
	$r = $h->run(static function (Response $res): void {
		$res->add('inherited', '42');
		$res->add('inherited_null', '42', null);
		$res->add('preserved', '42', Response::CAST_NONE);
		
		$res->add('question', [
			'id' => 9501,
			'choice_1' => '0',
			'choice_2' => '3.50',
			'choice_3' => null,
			'is_published' => true
		], Response::CAST_NONE);
		
		$res->reply();
	});
	
	same($r['body']['inherited'], 42);
	same($r['body']['inherited_null'], 42);
	same($r['body']['preserved'], '42');
	same($r['body']['question'], [
		'id' => 9501,
		'choice_1' => '0',
		'choice_2' => '3.50',
		'choice_3' => null,
		'is_published' => true
	]);
});

test('Response: CAST_NONE is the default policy', static function (): void {
	$h = new HatiAPIHandler();
	
	$r = $h->run(static function (Response $res): void {
		$res->add('preserved', '42');
		$res->add('automatic', '42', Response::CAST_AUTO);
		$res->add('integer', '42', Response::CAST_INT);
		$res->add('float', '3.50', Response::CAST_FLOAT);
		$res->add('boolean', 'false', Response::CAST_BOOL);
		$res->add('string', 42, Response::CAST_STRING);
		$res->reply();
	});
	
	same($r['body']['preserved'], '42');
	same($r['body']['automatic'], 42);
	same($r['body']['integer'], 42);
	same($r['body']['float'], 3.5);
	same($r['body']['boolean'], false);
	same($r['body']['string'], '42');
});

test('Response: custom auto-cast exclusions match exact field names recursively', static function (): void {
	$res = new Response(Response::CAST_AUTO);
	same($res->addAutoCastExclusions(['choice_1', 'SKU']), $res);
	$res->addAutoCastExclusions(['choice_2', 'sku']);
	
	$res->add('questions', [
		[
			'id' => '9501',
			'choice_1' => '0',
			'CHOICE_2' => '3.50',
			'choice_3' => null,
			'choice_10' => '10',
			'product_sku' => '123',
			'sku' => '123',
			'guardian_phone' => '123456'
		],
		[
			'id' => '9502',
			'choice_1' => 0,
			'choice_2' => null
		]
	]);
	
	same($res->getOutput()['questions'], [
		[
			'id' => 9501,
			'choice_1' => '0',
			'CHOICE_2' => '3.50',
			'choice_3' => null,
			'choice_10' => 10,
			'product_sku' => 123,
			'sku' => '123',
			'guardian_phone' => '123456'
		],
		[
			'id' => 9502,
			'choice_1' => 0,
			'choice_2' => null
		]
	]);
});

test('Response: exclusions apply only to auto casting and survive reset', static function (): void {
	$res = new Response(Response::CAST_AUTO);
	$res->add('before', '42');
	$res->addAutoCastExclusions(['before', 'choice_1', 'reference', 'items', 'records']);
	
	$res->add('choice_1', '42', Response::CAST_INT);
	$res->addFromMap(['reference' => '3.50'], ['reference' => Response::CAST_FLOAT]);
	$res->addToMap('question', 'choice_1', '0');
	$res->addMapToMap('question', ['reference' => '3.50', 'count' => '5']);
	$res->addToArray('items', '42');
	$res->add('records', ['count' => '3']);
	$res->add('preserved', '42', Response::CAST_NONE);
	
	same($res->getOutput(), [
		'before' => 42,
		'choice_1' => 42,
		'reference' => 3.5,
		'question' => ['choice_1' => '0', 'reference' => '3.50', 'count' => 5],
		'items' => ['42'],
		'records' => ['count' => 3],
		'preserved' => '42'
	]);
	
	$res->reset()->add('choice_1', '0');
	same($res->getOutput(), ['choice_1' => '0']);
	
	$res->setAutoCasting(Response::CAST_NONE);
	$res->add('count', '42', Response::CAST_AUTO);
	$res->add('reference', '3.50', Response::CAST_AUTO);
	same($res->getOutput()['count'], 42);
	same($res->getOutput()['reference'], '3.50');
});

test('Handler: exclusions propagate to routes and run without leaking response-local rules', static function () use ($a): void {
	$h = makeHandler();
	$h->setDefaultResponseCasting(Response::CAST_AUTO);
	same($h->addAutoCastExclusions(['sku']), $h);
	$h->addAutoCastExclusions(['reference', 'SKU']);
	
	$body = ['SKU' => '42', 'reference' => '3.50', 'count' => '5'];
	$expected = ['SKU' => '42', 'reference' => '3.50', 'count' => 5];
	$native = $h->post('probe', body: $body, context: $a);
	$http = http($h, 'POST', 'probe', ['body' => $body], $a);
	
	same($native['code'], 200);
	same($native['body']['parsed'], $expected);
	same(decoded($http)['parsed'], $expected);
	
	$first = $h->run(static function (Response $res): void {
		$res->addAutoCastExclusions(['local']);
		$res->addFromMap(['sku' => '42', 'reference' => '3.50', 'local' => '7'])->reply();
	});
	
	same($first['body']['sku'], '42');
	same($first['body']['reference'], '3.50');
	same($first['body']['local'], '7');
	
	$second = $h->run(static function (Response $res): void {
		$res->addFromMap(['sku' => '42', 'local' => '7'])->reply();
	});
	
	same($second['body']['sku'], '42');
	same($second['body']['local'], 7);
	
	$other = new HatiAPIHandler(responseCastBehavior: Response::CAST_AUTO);
	$result = $other->run(static function (Response $res): void {
		$res->add('sku', '42')->reply();
	});
	
	same($result['body']['sku'], 42);
});

test('Response and Handler: invalid exclusion fields are rejected atomically', static function (): void {
	$res = new Response(Response::CAST_AUTO);
	$h = new HatiAPIHandler(responseCastBehavior: Response::CAST_AUTO);
	
	foreach ([$res, $h] as $target) {
		foreach ([null, 42, false, [], '', '   '] as $invalid) {
			$rejected = false;
			
			try {
				$target->addAutoCastExclusions(['temporary', $invalid]);
			} catch (InvalidArgumentException) {
				$rejected = true;
			}
			
			same($rejected, true);
		}
		
		$target->addAutoCastExclusions([]);
	}
	
	$res->add('temporary', '42');
	same($res->getOutput()['temporary'], 42);
	
	$result = $h->run(static function (Response $res): void {
		$res->add('temporary', '42')->reply();
	});
	
	same($result['body']['temporary'], 42);
});

test('Transport: native execution never invokes JSON serialization', static function () use ($handler): void {
	$p = new SerializationProbe();
	$r = $handler->get('serialize', context: $p);
	same($r['body']['probe'], $p);
	same($p->calls, 0);
	$r = http($handler, 'GET', 'serialize', context: $p);
	same(decoded($r)['probe'], ['value' => 7]);
	same($p->calls, 1);
});

test('Transport: HTTP and internal structured response parity', static function () use ($handler, $a): void {
	$data = ['name' => 'Hati', 'flag' => false];
	$raw = json_encode($data, JSON_THROW_ON_ERROR);
	$i = $handler->post('probe', body: $data, rawBody: $raw, context: $a);
	$h = http($handler, 'POST', 'probe', ['raw_body' => $raw], $a);
	same($i['code'], 200);
	same($h['code'], 200);
	same($i['body'], decoded($h));
	same($i['headers'], $h['headers']);
	same($i['cookies'], $h['cookies']);
});

test('Transport: raw and empty string responses are not encoded', static function () use ($handler): void {
	foreach (['raw' => '0', 'empty-raw' => ''] as $path => $body) {
		$i = $handler->get('failure/' . $path);
		$h = http($handler, 'GET', 'failure/' . $path);
		same($i['code'], 200);
		same($i['body'], $body);
		same($h, $i);
		same($i['headers']['Content-Type'], $path === 'raw' ? 'text/plain' : 'application/octet-stream');
	}
});

test('Request: arguments, explicit query precedence, headers and cookies', static function () use ($handler, $a): void {
	$r = $handler->get('/probe/12/item?x=old&y=2', params: ['x' => 'new'],
		headers: ['X-PROBE' => 'header'], cookies: ['probe' => 'cookie'], context: $a);
	same($r['code'], 200);
	same($r['body']['params'], ['x' => 'new', 'y' => '2']);
	same($r['body']['args'], ['12', 'item']);
	same($r['body']['header'], 'header');
	same($r['body']['cookie'], 'cookie');
	$r = $handler->get('probe', context: $a);
	foreach (['args', 'params'] as $key) same($r['body'][$key], []);
	foreach (['header', 'cookie', 'parsed', 'raw'] as $key) same($r['body'][$key], null);
});

test('Request: all explicit body values preserved', static function () use ($handler, $a): void {
	foreach ([null, [], false, true, 0, '0', '', ['x' => 1]] as $body) {
		$r = $handler->post('probe', body: $body, context: $a);
		same($r['code'], 200);
		same($r['body']['parsed'], $body);
		same($r['body']['raw'], null);
	}
	foreach ([null, '', '0', '{"x":1}'] as $raw) {
		$r = $handler->post('probe', rawBody: $raw, context: $a);
		same($r['body']['raw'], $raw);
		same($r['body']['parsed'], null);
	}
});

test('Request: HTTP JSON scalar, invalid JSON and explicit null override', static function () use ($handler, $a): void {
	foreach (['0' => 0, 'false' => false, 'null' => null, 'broken' => null, '' => null] as $raw => $parsed) {
		$r = http($handler, 'POST', 'probe', ['raw_body' => (string) $raw], $a);
		$body = decoded($r);
		same($body['parsed'], $parsed);
		same($body['raw'], (string) $raw);
	}
	$r = http($handler, 'POST', 'probe', ['raw_body' => '{"x":1}', 'body' => null], $a);
	same(decoded($r)['parsed'], null);
});

test('Context: original identity reused, different and missing contexts isolated', static function () use ($handler, $a, $b): void {
	foreach ([$a, $a, $b] as $context) {
		$r = $handler->get('probe', context: $context);
		same($r['body']['user_id'], $context->userID);
		same($r['body']['context_id'], spl_object_id($context));
	}
	errorCode($handler->get('probe'), 401, 'AUTH_REQUIRED');
	errorCode(http($handler, 'GET', 'probe', ['context' => $a]), 401, 'AUTH_REQUIRED');
	same(decoded(http($handler, 'GET', 'probe', context: $b))['user_id'], 202);
});

test('Context: reference can be assigned only once', static function () use ($a, $b): void {
	$api = new ProbeAPI();
	$api->setContext($a);
	try {
		$api->setContext($b);
	} catch (Error) {
		return;
	}
	throw new RuntimeException('Context reassignment was accepted');
});

function checkNested(array $body): void
{
	same($body['before'], $body['after']);
	same($body['before']['user_id'], 101);
	same($body['before']['parsed'], ['outer' => true]);
	same($body['inner']['code'], 200);
	same($body['inner']['body']['user_id'], 202);
	foreach (['header', 'cookie', 'parsed', 'raw'] as $key) same($body['inner']['body'][$key], null);
	same($body['inner']['body']['params'], []);
	same($body['guest_code'], 401);
}

test('Context: nested dispatch does not overwrite outer request or identity', static function () use ($handler, $a): void {
	$r = $handler->post('nested', params: ['marker' => 'outer'], headers: ['X-Probe' => 'outer'],
		cookies: ['probe' => 'outer'], body: ['outer' => true], rawBody: '{"outer":true}', context: $a);
	same($r['code'], 200);
	checkNested($r['body']);
});

test('Authentication: lifecycle order, public extension and private extension', static function () use ($handler, $a): void {
	same($handler->get('probe', context: $a)['code'], 200);
	same(ProbeAPI::$trace, ['init', 'publicMethod', 'authenticate:GET', 'execute:get']);
	errorCode($handler->get('probe'), 401, 'AUTH_REQUIRED');
	same(ProbeAPI::$trace, ['init', 'publicMethod', 'authenticate:GET']);
	same($handler->get('probe/public-info')['code'], 200);
	same(ProbeAPI::$trace, ['init', 'publicMethod', 'execute:publicInfo']);
	errorCode($handler->get('probe/private-info'), 401, 'AUTH_REQUIRED');
	same($handler->get('probe/private-info', context: $a)['code'], 200);
	same(ProbeAPI::$trace, ['init', 'publicMethod', 'authenticate:privateInfo', 'execute:privateInfo']);
});

test('Visibility: most specific internal route blocked before init, including public extension', static function () use ($handler, $a): void {
	$n = ProbeAPI::$initCount;
	foreach (['probe/private', 'probe/private/public-info', 'probe/private/123'] as $api) {
		errorCode(http($handler, 'GET', $api, context: $a), 404, 'API_NOT_FOUND');
	}
	same(ProbeAPI::$initCount, $n);
	same($handler->get('probe/private', context: $a)['code'], 200);
	errorCode($handler->get('probe/private'), 401, 'AUTH_REQUIRED');
	same($handler->get('probe/private/public-info')['code'], 200);
});

test('Visibility: client-controlled source flags do not grant access', static function () use ($handler, $a): void {
	$r = http($handler, 'GET', 'probe/private', [
		'internal' => true, 'internal_only' => false,
		'params' => ['internal' => true], 'headers' => ['X-Internal' => 'true'],
		'cookies' => ['internal' => 'true'], 'body' => ['internal' => true]
	], $a);
	errorCode($r, 404, 'API_NOT_FOUND');
});

test('Registry: boolean visibility and conflicting duplicate routes', static function () use ($handler, $a): void {
	$base = ['path' => 'probe/private', 'handler' => ProbeAPI::class, 'method' => 'GET'];
	foreach ([null, 0, 1, 'false', 'true', []] as $invalid) {
		expectTrunk(static fn() => $handler->register($base + ['internal_only' => $invalid]));
	}
	expectTrunk(static fn() => $handler->register($base));
	expectTrunk(static fn() => $handler->register($base + ['internal_only' => false]));
	$handler->register($base + ['internal_only' => true]);
	errorCode(http($handler, 'GET', 'probe/private', context: $a), 404, 'API_NOT_FOUND');
});

test('Registry: same-path merge retains methods and extensions', static function () use ($a): void {
	$h = new HatiAPIHandler();
	$h->register(['path' => 'merge', 'handler' => ProbeAPI::class, 'method' => 'GET']);
	$h->register(['path' => 'merge', 'handler' => ProbeAPI::class, 'method' => 'POST', 'extension' => 'public-info']);
	same($h->get('merge', context: $a)['code'], 200);
	same($h->post('merge', context: $a)['code'], 200);
	same($h->get('merge/public-info')['code'], 200);
	errorCode($h->put('merge', context: $a), 405, 'METHOD_NOT_ALLOWED');
});

test('Routing: missing path, unsupported method, unknown route and extension arguments', static function () use ($handler, $a): void {
	errorCode($handler->get(''), 400, 'INVALID_REQUEST');
	errorCode($handler->call('TRACE', 'probe'), 405, 'METHOD_NOT_ALLOWED');
	errorCode($handler->get('missing'), 404, 'API_NOT_FOUND');
	errorCode($handler->post('probe/private', context: $a), 405, 'METHOD_NOT_ALLOWED');
	$r = $handler->get('probe/public-info/42');
	same($r['body']['target'], 'publicInfo');
	same($r['body']['args'], ['42']);
});

test('Routing: all five shortcuts forward all arguments to call', static function () use ($handler, $a): void {
	foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
		$shortcut = strtolower($method);
		$args = ['params' => ['x' => 1], 'headers' => ['X-Probe' => 'h'], 'cookies' => ['probe' => 'c'],
			'body' => ['x' => 1], 'rawBody' => 'raw', 'context' => $a];
		$expected = $handler->call($method, 'probe/9', ...$args);
		$actual = $handler->$shortcut('probe/9', ...$args);
		same($actual['code'], 200);
		same($actual['body']['method'], $method);
		same($actual, $expected);
	}
});

test('Versioning: active, deprecated, retired, fallback and unsupported', static function () use ($a): void {
	$h = new HatiAPIHandler();
	$h->enableVersioning('3.0')->register(['path' => 'version', 'handler' => VersionAPI::class, 'method' => 'GET']);
	$r = $h->get('v2.0/version', context: $a);
	same($r['code'], 200);
	same($r['body']['response']['api'], ['version_served' => '2.0', 'version_requested' => '2.0']);
	$r = $h->get('v2.1/version', context: $a);
	same($r['body']['version'], '2.0');
	same($r['body']['requested_version'], '2.1');
	$r = $h->get('v1.1/version', context: $a);
	same($r['code'], 200);
	same($r['body']['response']['api']['suggested_version'], '2.0');
	same($r['body'], decoded(http($h, 'GET', 'v1.1/version', context: $a)));
	errorCode($h->get('v1.0/version', context: $a), 400, 'API_VERSION_RETIRED');
	errorCode($h->get('version', context: $a), 400, 'API_VERSION_REQUIRED');
	errorCode($h->get('v4.0/version', context: $a), 400, 'API_VERSION_UNSUPPORTED');
});

test('Errors: Trunk, unexpected exceptions and missing response', static function () use ($handler): void {
	foreach (['failure/forbidden' => [403, 'DENIED'], 'failure' => [500, 'INTERNAL_ERROR']] as $api => [$status, $code]) {
		$i = $handler->get($api);
		$h = http($handler, 'GET', $api);
		errorCode($i, $status, $code);
		same($i['body'], decoded($h));
	}
	same($handler->get('failure/forbidden')['headers']['X-Test'], 'error');
	same($handler->get('failure')['body']['response']['msg'], 'Internal server error');
	errorCode($handler->post('failure'), 501, 'API_NO_RESPONSE');
	errorCode($handler->run(static function (Response $res): void {}), 501, 'API_NO_RESPONSE');
});

test('Errors: serialization failure isolated at HTTP boundary', static function () use ($handler): void {
	$i = $handler->get('failure/invalid-json');
	same($i['code'], 200);
	same(is_infinite($i['body']['invalid']), true);
	$h = http($handler, 'GET', 'failure/invalid-json');
	errorCode($h, 500, 'INTERNAL_ERROR');
	same($h['cookies'], []);
});

test('Hooks: order and exactly once on successful and controlled error responses', static function () use ($a): void {
	$h = makeHandler();
	$trace = [];
	$h->addResponseHook(static function (Response $res) use (&$trace): void {
		$trace[] = 'first';
		$res->addMeta('hook', 'first');
	});
	$h->addResponseHook(static function (Response $res) use (&$trace): void {
		$trace[] = 'second';
		$res->addMeta('hook', 'second');
	});
	foreach (['probe', 'failure/forbidden'] as $api) {
		$trace = [];
		$r = $h->get($api, context: $a);
		same($trace, ['first', 'second']);
		same($r['body']['response']['hook'], 'second');
		$trace = [];
		$r = http($h, 'GET', $api, context: $a);
		same($trace, ['first', 'second']);
		same(decoded($r)['response']['hook'], 'second');
	}
});

test('Hooks: failing hook returns controlled internal 500, not an escaped exception', static function () use ($a): void {
	$h = makeHandler();
	$calls = 0;
	
	$h->addResponseHook(static function (Response $res) use (&$calls): void {
		$calls++;
		throw new RuntimeException('fixture hook failure');
	});
	
	errorCode($h->get('probe', context: $a), 500, 'INTERNAL_ERROR');
	
	same($calls, 1);
});

test('Hooks: error response hook failure returns controlled internal 500', static function (): void {
	$h = makeHandler();
	$h->addResponseHook(static function (Response $res): void {
		throw new RuntimeException('fixture hook failure');
	});
	errorCode($h->get('failure/forbidden'), 500, 'INTERNAL_ERROR');
});

test('Hooks: run and HTTP return controlled errors when hooks fail', static function () use ($a): void {
	$h = makeHandler();
	$h->addResponseHook(static function (Response $res): void {
		throw new RuntimeException('fixture hook failure');
	});
	errorCode(http($h, 'GET', 'probe', context: $a), 500, 'INTERNAL_ERROR');
	errorCode($h->run(static function (Response $res): void {
		$res->reply();
	}), 500, 'INTERNAL_ERROR');
});

/**
 * Real HTTP integration on a temporary loopback-only PHP server.
 * The CLI checks above do not exercise php://input or native HTTP headers.
 */
function withHttpServer(callable $callback): void
{
	if (!function_exists('proc_open')) throw new RuntimeException('proc_open required for --http');
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	if ($socket === false) throw new RuntimeException('Could not reserve loopback port: ' . $errstr);
	$address = stream_socket_get_name($socket, false);
	fclose($socket);
	if ($address === false) throw new RuntimeException('Could not determine loopback address');
	$log = tempnam(sys_get_temp_dir(), 'hati-api-');
	if ($log === false) throw new RuntimeException('Could not create server log');
	$process = null;
	try {
		$process = proc_open([PHP_BINARY, '-S', $address, __FILE__],
			[0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
		if (!is_resource($process)) throw new RuntimeException('Could not start PHP test server');
		fclose($pipes[0]);
		$ready = false;
		for ($i = 0; $i < 50; $i++) {
			$connection = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
			if ($connection !== false) {
				fclose($connection);
				$ready = true;
				break;
			}
			if (!proc_get_status($process)['running']) break;
			usleep(100000);
		}
		if (!$ready) throw new RuntimeException('PHP server did not start: ' . file_get_contents($log));
		$callback('http://' . $address);
	} finally {
		if (is_resource($process)) {
			proc_terminate($process);
			proc_close($process);
		}
		unlink($log);
	}
}

function realHttp(string $base, string $query, string $method = 'GET', ?string $body = null): array
{
	$options = ['method' => $method, 'ignore_errors' => true, 'timeout' => 5,
		'header' => "Content-Type: application/json\r\nX-Probe: outer\r\nCookie: probe=outer\r\n"];
	if ($body !== null) $options['content'] = $body;
	$stream = stream_context_create(['http' => $options]);
	// The stream response metadata API also works on PHP 8.5, without the deprecated magic variable.
	$fp = fopen($base . '/?' . $query, 'r', false, $stream);
	if ($fp === false) throw new RuntimeException('HTTP request failed');
	try {
		$metadata = stream_get_meta_data($fp);
		$raw = stream_get_contents($fp);
	} finally {
		fclose($fp);
	}
	if (!preg_match('/^HTTP\/\S+ (\d{3})/', $metadata['wrapper_data'][0] ?? '', $match)) {
		throw new RuntimeException('No HTTP status line');
	}
	return ['code' => (int) $match[1], 'body' => $raw];
}

if (in_array('--http', $argv, true)) {
	test('Real HTTP: native request hydration, nested isolation and external visibility', static function (): void {
		withHttpServer(static function (string $base): void {
			$r = realHttp($base, 'api=nested&marker=outer', 'POST', '{"outer":true}');
			same($r['code'], 200);
			$body = decoded($r);
			checkNested($body);
			same($body['before']['params'], ['marker' => 'outer']);
			same($body['before']['header'], 'outer');
			same($body['before']['cookie'], 'outer');
			same($body['before']['raw'], '{"outer":true}');
			$r = realHttp($base, 'api=probe/private&internal=1');
			errorCode($r, 404, 'API_NOT_FOUND');
			$r = realHttp($base, 'api=probe', 'POST', '0');
			same(decoded($r)['parsed'], 0);
			same(decoded($r)['raw'], '0');
		});
	});
} else {
	echo 'SKIP real HTTP integration (run with --http before release)' . PHP_EOL;
}

echo PHP_EOL . "Passed: $passed; Failed: $failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
