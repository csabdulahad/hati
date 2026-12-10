<?php

/** @noinspection SpellCheckingInspection */

namespace Hati\API;

use Hati\Trunk;
use Hati\Util\Request;
use Hati\Util\Text;
use Hati\Util\Util;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Throwable;

/**
 * Default handler implementation for API requests. This class makes it super simple
 * to build up APIs. It handles the API request routing to right class down to right
 * method. It validates request method and API path matching. For any error, it handles
 * the reporting back to the requester with correct HTTP status code & message.
 * */

final class HatiAPIHandler
{

	private const array SUPPORTED_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
	
	private const string VERSION_PATTERN = '/^[0-9]+(?:\.[0-9]+)*$/';
	private const string URL_VERSION_PATTERN = '/^v([0-9]+(?:\.[0-9]+)*)$/i';

	private bool $debug;
	
	/** Whether URL-based API versioning is enabled. */
	private bool $useVersioning = false;

	/** Highest API version clients are allowed to request. */
	private ?string $maxApiVersion = null;
	
	// default casting policy for Response objects created by the handler
	private string $responseCastBehavior = Response::CAST_NONE;
	
	/** @var string[] */
	private array $autoCastExclusions = [];
	
	/**
	 * Hooks attached to every Response created by this handler.
	 *
	 * @var callable[]
	 */
	private array $responseHooks = [];

	/**
	 * Path-keyed route registry.
	 *
	 * [
	 *     'user' => [
	 *         'path' => 'user',
	 *         'handler' => UserAPI::class,
	 *         'methods' => ['GET', 'POST'],
	 *         'extensions' => ['reset-password' => 'resetPassword'],
	 *         'internal_only' => false
	 *     ]
	 * ]
	 */
	private array $apis = [];
	
	/**
	 * Creates a new API handler instance. The handler owns its own API route registry.
	 *
	 * When debug mode is enabled, unexpected implementation errors are returned with
	 * file and line information. When disabled, implementation errors are returned as
	 * a generic 500 API response.
	 *
	 * @param bool $debug Whether implementation errors should expose detailed debug information.
	 * @param string $responseCastBehavior Default Response casting policy.
	 *                                     Allowed: Response::CAST_NONE, Response::CAST_AUTO.
	 */
	public function __construct(bool $debug = false, string $responseCastBehavior = Response::CAST_NONE)
	{
		$this->debug = $debug;
		$this->setDefaultResponseCasting($responseCastBehavior);
	}
	
	/**
	 * Handles an HTTP API request and returns a serialized response.
	 *
	 * Explicit request values override the native HTTP request data.
	 * Does not emit headers, cookies or body content.
	 *
	 * @param ?object $context Application-defined execution context.
	 */
	public function handleHttp(array $request = [], ?object $context = null): array
	{
		try {
			$hasBody = array_key_exists('body', $request);
			
			$request = array_replace(
				$this->nativeRequest(),
				$request
			);
			
			if (!$hasBody && is_string($request['raw_body'])) {
				$request['body'] = json_decode(
					$request['raw_body'],
					true
				);
			}
			
			$response = $this->dispatch($request, $context, internal: false);
			
			if (is_array($response['body'])) {
				$response['body'] = json_encode(
					$response['body'],
					JSON_UNESCAPED_UNICODE |
					JSON_UNESCAPED_SLASHES |
					JSON_THROW_ON_ERROR
				);
			}
			
			return $response;
		} catch (Throwable $e) {
			return [
				'code' => 500,
				'headers' => [
					'Content-Type' => 'application/json; charset=utf-8'
				],
				'cookies' => [],
				'body' => '{"response":{"status":"ERROR","msg":"Internal server error","code":"INTERNAL_ERROR"}}'
			];
		}
	}
	
	/**
	 * Executes a registered API using explicitly supplied request data.
	 *
	 * Handles routing, version resolution, authentication,
	 * execution and response finalization.
	 *
	 * Returns a native response without emitting HTTP output.
	 */
	private function dispatch(array $request, ?object $context, bool $internal): array
	{
		$apiInfo = null;
		
		try {
			$request = $this->normalizeRequest($request);
			
			$versionRequest = $this->extractVersionRequest($request['api']);
			$request['api'] = $versionRequest['path'];
			
			$route = $this->matchRoute($request['api']);
			
			if ($route === null || (!$internal && $route['internal_only'])) {
				Trunk::http404(
					'API not found',
					'API_NOT_FOUND'
				);
			}
			
			$segments 	= $this->extraSegments($request['api'], $route['path']);
			$target 	= $this->resolveTarget($route, $segments, $request['method']);
			
			$api = $this->createAPI($route['handler']);
			$api->setContext($context);
			
			$versionContext = $this->resolveVersionContext($api, $versionRequest['requested_version']);
			$apiInfo 		= $this->buildAPIInfo($versionContext);
			$response 		= $this->createResponse($apiInfo);
			
			
			$api->setAPIVersions(
				$versionContext['request_version'],
				$versionContext['version']
			);
			
			$api->setHeaders($request['headers']);
			$api->setCookies($request['cookies']);
			$api->setArgs($target['args']);
			$api->setParams($request['params']);
			
			$api->setRequestMethod($request['method']);
			
			$api->setBody($request['body']);
			$api->setRawBody($request['raw_body']);
			
			$api->init();
			$api->publicMethod();
			
			if ($api->isPrivateMethod($target['auth_name'])) {
				$api->authenticate($target['auth_name'], $response);
			}
			
			$method = $target['target'];
			$api->$method($response);
			
			$response->error(
				501,
				'API did not produce a response',
				'API_NO_RESPONSE'
			);
		} catch (Trunk $e) {
			return $this->handleTrunk($e, $apiInfo);
		} catch (Throwable $e) {
			return $this->internalError($e, $apiInfo);
		}
	}
	
	/**
	 * Registers an API endpoint with this handler.
	 *
	 * Each API must define a path, a fully qualified handler class name, and one or
	 * more supported HTTP methods. The handler class must exist, be instantiable, and
	 * extend {@link HatiAPI}. File-path handlers are not supported.
	 *
	 * The optional internal_only property must be a boolean.
	 * It defaults to false.
	 *
	 * Internal-only APIs can be invoked through call(), but
	 * are not accessible through handleHttp().
	 *
	 * Repeated registrations of the same path must have
	 * matching internal_only configurations.
	 *
	 * The `extension` value is optional and may be either a string or an array of
	 * strings. Extensions are matched as the first path segment after the registered
	 * API path and take precedence over HTTP verb dispatch.
	 *
	 * Extension names are registered as endpoint path segments. If an extension uses
	 * kebab-case, it is converted to camelCase when resolving the PHP method name.
	 *
	 * Example:
	 * <code>
	 * [
	 *     'path' => 'user',
	 *     'handler' => \App\Api\UserAPI::class,
	 *     'method' => ['GET', 'POST'],
	 *     'extension' => ['login', 'reset-password']
	 * ]
	 * </code>
	 *
	 * - GET/POST /v1/user to the get()/post() methods
	 * - /v1/user/login to login()
	 * - /v1/user/reset-password to resetPassword()
	 *
	 * The version segment is resolved and removed before matching the registered path.
	 *
	 * Re-registering the same path with the same handler merges methods and extensions.
	 * Re-registering the same path with a different handler is treated as a registry error.
	 *
	 * @param array $api API endpoint configuration.
	 * @return HatiAPIHandler Returns this handler for method chaining.
	 */
	public function register(array $api): HatiAPIHandler
	{
		$handlerClass = $api['handler'] ?? null;
		
		if (!is_string($handlerClass) || trim($handlerClass) === '') {
			Trunk::http500('API-Registry: API must have a handler class');
		}
		
		if (str_ends_with($handlerClass, '.php')) {
			Trunk::http500('API-Registry: Handler must be a fully qualified class name, not a PHP file path');
		}
		
		if (!class_exists($handlerClass)) {
			Trunk::http500('API-Registry: Handler class does not exist: ' . $handlerClass);
		}
		
		if (!is_subclass_of($handlerClass, HatiAPI::class)) {
			Trunk::http500('API-Registry: Handler must extend ' . HatiAPI::class);
		}
		
		try {
			$reflection = new ReflectionClass($handlerClass);
		} catch (ReflectionException $e) {
			Trunk::http500('API-Registry: Failed to register API: ' . $e->getMessage());
		}
		
		if (!$reflection->isInstantiable()) {
			Trunk::http500('API-Registry: Handler class is not instantiable: ' . $handlerClass);
		}
		
		$path = $this->normalizePath($api['path'] ?? '');
		
		if ($path === '') {
			Trunk::http500('API-Registry: API path is missing');
		}
		
		$methods = $this->normalizeMethods($api['method'] ?? null);
		$extensions = $this->normalizeExtensions($handlerClass, $api['extension'] ?? null);
		
		$internalOnly = array_key_exists('internal_only', $api) ? $api['internal_only'] : false;
		
		if (!is_bool($internalOnly)) {
			Trunk::http500('API-Registry: internal_only must be a boolean');
		}
		
		if (isset($this->apis[$path])) {
			$existing = $this->apis[$path];
			
			if ($existing['handler'] !== $handlerClass) {
				Trunk::http500('API-Registry: API path already registered with a different handler: ' . $path);
			}
			
			if ($existing['internal_only'] !== $internalOnly) {
				Trunk::http500('API-Registry: Conflicting internal_only configuration: ' . $path);
			}
			
			$this->apis[$path]['methods'] = array_values(array_unique([
				...$existing['methods'],
				...$methods
			]));
			
			foreach ($extensions as $endpoint => $method) {
				if (
					isset($this->apis[$path]['extensions'][$endpoint]) &&
					$this->apis[$path]['extensions'][$endpoint] !== $method
				) {
					Trunk::http500('API-Registry: Extension already registered differently: ' . $endpoint);
				}
				
				$this->apis[$path]['extensions'][$endpoint] = $method;
			}
			
			return $this;
		}
		
		$this->apis[$path] = [
			'path' => $path,
			'handler' => $handlerClass,
			'methods' => $methods,
			'extensions' => $extensions,
			'internal_only' => $internalOnly
		];
		
		return $this;
	}

	/**
	 * Enables URL-based API versioning.
	 *
	 * The first API path segment must then be a version such as v2 or v3.0.1.
	 * The supplied value is the highest version clients are allowed to request.
	 *
	 * @param string $maxVersion Maximum requestable API version.
	 */
	public function enableVersioning(string $maxVersion): HatiAPIHandler
	{
		$this->maxApiVersion = $this->normalizeVersion($maxVersion, 'enableVersioning');
		$this->useVersioning = true;

		return $this;
	}

	/**
	 * Calls a registered API internally and returns the response array.
	 *
	 * This method is the internal-call equivalent of handling an HTTP request. It does
	 * not use HTTP, does not emit output, and does not terminate the process. The call
	 * is routed through the same handler logic as a normal request.
	 *
	 * The API path may contain a query string. Query params found in the API path are
	 * merged with the provided params array, with explicitly provided params taking
	 * precedence.
	 *
	 * @param string $method HTTP request method such as GET, POST, PUT, PATCH, or DELETE.
	 * @param string $api API path, optionally including query string.
	 * @param array $params Query parameters to inject into the API.
	 * @param array $headers Request headers to inject into the API.
	 * @param array $cookies Request cookies to inject into the API.
	 * @param mixed $body Parsed request body value, if available.
	 * @param ?string $rawBody Raw request body string, if available.
	 * @param ?object $context Application-defined execution context.
	 *
	 * @return array Response array containing HTTP status code, headers, cookies, and body.
	 */
	public function call(string $method, string $api, array $params = [], array $headers = [], array $cookies = [], mixed $body = null, ?string $rawBody = null, ?object $context = null): array
	{
		return $this->dispatch([
			'method' => $method,
			'api' => $api,
			'params' => $params,
			'headers' => $headers,
			'cookies' => $cookies,
			'body' => $body,
			'raw_body' => $rawBody
		], $context, internal: true);
	}
	
	/**
	 * Invokes a registered API internally using GET.
	 */
	public function get(
		string $api,
		array $params = [],
		array $headers = [],
		array $cookies = [],
		mixed $body = null,
		?string $rawBody = null,
		?object $context = null
	): array
	{
		return $this->call('GET', $api, $params, $headers, $cookies, $body, $rawBody, $context);
	}
	
	/**
	 * Invokes a registered API internally using POST.
	 */
	public function post(
		string $api,
		array $params = [],
		array $headers = [],
		array $cookies = [],
		mixed $body = null,
		?string $rawBody = null,
		?object $context = null
	): array
	{
		return $this->call('POST', $api, $params, $headers, $cookies, $body, $rawBody, $context);
	}
	
	/**
	 * Invokes a registered API internally using PUT.
	 */
	public function put(
		string $api,
		array $params = [],
		array $headers = [],
		array $cookies = [],
		mixed $body = null,
		?string $rawBody = null,
		?object $context = null
	): array
	{
		return $this->call('PUT', $api, $params, $headers, $cookies, $body, $rawBody, $context);
	}
	
	/**
	 * Invokes a registered API internally using PATCH.
	 */
	public function patch(
		string $api,
		array $params = [],
		array $headers = [],
		array $cookies = [],
		mixed $body = null,
		?string $rawBody = null,
		?object $context = null
	): array
	{
		return $this->call('PATCH', $api, $params, $headers, $cookies, $body, $rawBody, $context);
	}
	
	/**
	 * Invokes a registered API internally using DELETE.
	 */
	public function delete(
		string $api,
		array $params = [],
		array $headers = [],
		array $cookies = [],
		mixed $body = null,
		?string $rawBody = null,
		?object $context = null
	): array
	{
		return $this->call('DELETE', $api, $params, $headers, $cookies, $body, $rawBody, $context);
	}
	
	/**
	 * Runs a callable as a Hati-style API action.
	 *
	 * The callable receives a {@link Response} object and is expected to finalize the
	 * response by calling {@link Response::reply()}. If the callable does not produce
	 * a response, a 501 API response is returned.
	 *
	 * This method is useful for small API-like tasks, tests, scripts, or adapters that
	 * want the Hati response flow without registering a full API class and route.
	 *
	 * @param callable $fun Function to execute. It receives a Response object.
	 * @return array Response array containing HTTP status code, headers, cookies, and body.
	 */
	public function run(callable $fun): array
	{
		try {
			$response = $this->createResponse();
			
			$fun($response);
			
			Trunk::http501(
				'API did not produce a response',
				'API_NO_RESPONSE'
			);
			
		} catch (Trunk $e) {
			return $this->handleTrunk($e);
		} catch (Throwable $e) {
			return $this->internalError($e);
		}
	}
	
	/**
	 * Sets the default casting policy for Response objects created by this handler.
	 *
	 * This affects responses created inside dispatch() and run(). Only response-level
	 * policies are allowed; explicit scalar casts such as CAST_INT, CAST_FLOAT,
	 * CAST_BOOL, and CAST_STRING remain per-value Response rules.
	 *
	 * @param string $responseCastBehavior Response::CAST_NONE or Response::CAST_AUTO.
	 * @return HatiAPIHandler
	 *
	 * @throws InvalidArgumentException If the casting policy is invalid.
	 */
	public function setDefaultResponseCasting(string $responseCastBehavior): HatiAPIHandler
	{
		if (!in_array($responseCastBehavior, [Response::CAST_NONE, Response::CAST_AUTO], true)) {
			throw new InvalidArgumentException('Invalid response cast behavior.');
		}
		
		$this->responseCastBehavior = $responseCastBehavior;
		return $this;
	}
	
	/**
	 * Registers a hook that runs immediately before any Response created by
	 * this handler is finalized.
	 *
	 * Multiple hooks may be registered and execute in registration order.
	 * Hooks may inspect or modify the Response, but must not finalize it.
	 *
	 * @param callable(Response): void $hook
	 */
	public function addResponseHook(callable $hook): HatiAPIHandler
	{
		$this->responseHooks[] = $hook;
		return $this;
	}
	
	/**
	 * Returns the default casting policy for Response objects created by this handler.
	 */
	public function getDefaultResponseCasting(): string
	{
		return $this->responseCastBehavior;
	}
	
	/**
	 * Adds automatic casting exclusions to every newly created Response.
	 *
	 * Existing built-in exclusions remain effective.
	 *
	 * @param string[] $fields Field names to exclude.
	 */
	public function addAutoCastExclusions(array $fields): HatiAPIHandler
	{
		$fields = Response::normalizeAutoCastExclusions($fields);
		
		$this->autoCastExclusions = array_values(array_unique([
			...$this->autoCastExclusions,
			...$fields
		]));
		
		return $this;
	}
	
	private static function getFullErrorMsg(Throwable $e): string
	{
		return sprintf(
			'%s in %s at line %s',
			ucfirst($e->getMessage()),
			$e->getFile(),
			$e->getLine()
		);
	}
	
	/**
	 * Extracts and removes the leading URL version segment when versioning is enabled.
	 *
	 * @return array{path: string, requested_version: ?string}
	 */
	private function extractVersionRequest(string $path): array
	{
		if (!$this->useVersioning) {
			return [
				'path' => $path,
				'requested_version' => null
			];
		}

		$segments = explode('/', $path);
		$versionSegment = $segments[0] ?? '';

		if (!preg_match(self::URL_VERSION_PATTERN, $versionSegment, $matches)) {
			Trunk::http400(
				'Missing API version',
				'API_VERSION_REQUIRED'
			);
		}
		
		$requestedVersion = $matches[1];

		if (
			$this->maxApiVersion === null ||
			version_compare($requestedVersion, $this->maxApiVersion, '>')
		) {
			Trunk::http400(
				'Unknown API version ' . $requestedVersion,
				'API_VERSION_UNSUPPORTED'
			);
		}

		array_shift($segments);
		
		return [
			'path' => implode('/', $segments),
			'requested_version' => $requestedVersion
		];
	}
		
	/**
	 * Resolves the version that will actually serve the request for the matched API.
	 *
	 * @return array{
	 *     request_version: ?string,
	 *     version: ?string,
	 *     state: string,
	 *     message: ?string,
	 *     suggested_version: ?string
	 * }
	 */
	private function resolveVersionContext(HatiAPI $api, ?string $requestedVersion): array
	{
		if (!$this->useVersioning) {
			return [
				'request_version' => null,
				'version' => null,
				'state' => 'disabled',
				'message' => null,
				'suggested_version' => null
			];
		}

		if ($requestedVersion === null) {
			Trunk::http400(
				'Missing API version',
				'API_VERSION_REQUIRED'
			);
		}

		$map = $api->versionMap();

		if ($map === null) {
			return [
				'request_version' => $requestedVersion,
				'version' => $requestedVersion,
				'state' => HatiAPI::VERSION_ACTIVE,
				'message' => null,
				'suggested_version' => null
			];
		}
				
		$map = $this->normalizeVersionMap($map, $api::class);
		$versions = $this->sortVersions(array_keys($map));
		$smallestVersion = $versions[0];

		if (version_compare($requestedVersion, $smallestVersion, '<')) {
			Trunk::http400(
				'Unknown API version ' . $requestedVersion,
				'API_VERSION_UNSUPPORTED'
			);
		}

		$matchedVersion = $this->findEquivalentVersion($versions, $requestedVersion);

		if ($matchedVersion !== null) {
			$status = $map[$matchedVersion];

			if ($status === HatiAPI::VERSION_RETIRED) {
				$suggestedVersion = $this->findSuggestedActiveVersion($map, $requestedVersion);
				Trunk::http400(
					$this->retiredVersionMessage($matchedVersion, $suggestedVersion),
					'API_VERSION_RETIRED'
				);
			}
		
			if ($status === HatiAPI::VERSION_DEPRECATED) {
				$suggestedVersion = $this->findSuggestedActiveVersion($map, $requestedVersion);

				return [
					'request_version' => $requestedVersion,
					'version' => $matchedVersion,
					'state' => HatiAPI::VERSION_DEPRECATED,
					'message' => $this->deprecatedVersionMessage($matchedVersion, $suggestedVersion),
					'suggested_version' => $suggestedVersion
				];
			}
				
			return [
				'request_version' => $requestedVersion,
				'version' => $matchedVersion,
				'state' => HatiAPI::VERSION_ACTIVE,
				'message' => null,
				'suggested_version' => null
			];
		}

		$fallbackVersion = $this->findGreatestActiveVersionAtOrBelow($map, $requestedVersion);

		if ($fallbackVersion === null) {
			Trunk::http400(
				'Unknown API version ' . $requestedVersion,
				'API_VERSION_UNSUPPORTED'
			);
		}

		return [
			'request_version' => $requestedVersion,
			'version' => $fallbackVersion,
			'state' => HatiAPI::VERSION_ACTIVE,
			'message' => null,
			'suggested_version' => null
		];
	}

	/** @return array<string, string> */
	private function normalizeVersionMap(array $map, string $apiClass): array
	{
		if ($map === []) {
			Trunk::http500('API-Versioning: versionMap() cannot return an empty array: ' . $apiClass);
		}

		$normalized = [];
		
		$allowedStatuses = [
			HatiAPI::VERSION_ACTIVE,
			HatiAPI::VERSION_DEPRECATED,
			HatiAPI::VERSION_RETIRED
		];

		foreach ($map as $version => $status) {
			if (!is_string($version) && !is_int($version)) {
				Trunk::http500('API-Versioning: versionMap() contains an invalid version key: ' . $apiClass);
			}

			$version = $this->normalizeVersion((string) $version, $apiClass . '::versionMap');

			if ($this->maxApiVersion !== null && version_compare($version, $this->maxApiVersion, '>')) {
				Trunk::http500(sprintf(
					'API-Versioning: Version %s in %s::versionMap() exceeds the handler maximum %s',
					$version,
					$apiClass,
					$this->maxApiVersion
				));
			}

			foreach (array_keys($normalized) as $existingVersion) {
				if (version_compare($existingVersion, $version, '==')) {
					Trunk::http500(sprintf(
						'API-Versioning: Duplicate equivalent versions %s and %s in %s::versionMap()',
						$existingVersion,
						$version,
						$apiClass
					));
				}
			}

			if (!is_string($status)) {
				Trunk::http500('API-Versioning: Version statuses must be strings in ' . $apiClass . '::versionMap()');
			}

			$status = strtolower(trim($status));

			if (!in_array($status, $allowedStatuses, true)) {
				Trunk::http500(sprintf(
					'API-Versioning: Invalid status "%s" for version %s in %s::versionMap()',
					$status,
					$version,
					$apiClass
				));
			}

			$normalized[$version] = $status;
		}

		return $normalized;
	}

	/** @param string[] $versions
	 *  @return string[]
	 */
	private function sortVersions(array $versions): array
	{
		usort($versions, static fn(string $a, string $b): int => version_compare($a, $b));
		return $versions;
	}

	/** @param string[] $versions */
	private function findEquivalentVersion(array $versions, string $requestedVersion): ?string
	{
		return array_find($versions, fn($version) => version_compare($version, $requestedVersion, '=='));
	}

	/** @param array<string, string> $map */
	private function findGreatestActiveVersionAtOrBelow(array $map, string $requestedVersion): ?string
	{
		$activeVersions = [];

		foreach ($map as $version => $status) {
			if (
				$status === HatiAPI::VERSION_ACTIVE &&
				version_compare($version, $requestedVersion, '<=')
			) {
				$activeVersions[] = $version;
			}
		}

		if ($activeVersions === []) {
			return null;
		}

		$activeVersions = $this->sortVersions($activeVersions);
		return $activeVersions[array_key_last($activeVersions)];
	}

	/** @param array<string, string> $map */
	private function findSuggestedActiveVersion(array $map, string $requestedVersion): ?string
	{
		$activeVersions = [];

		foreach ($map as $version => $status) {
			if ($status === HatiAPI::VERSION_ACTIVE) {
				$activeVersions[] = $version;
			}
		}

		if ($activeVersions === []) {
			return null;
		}

		$activeVersions = $this->sortVersions($activeVersions);

		foreach ($activeVersions as $version) {
			if (version_compare($version, $requestedVersion, '>')) {
				return $version;
			}
		}

		return $activeVersions[array_key_last($activeVersions)];
	}

	private function deprecatedVersionMessage(string $version, ?string $suggestedVersion): string
	{
		if ($suggestedVersion !== null) {
			return sprintf(
				'API version %s will be removed soon. Please upgrade to API version %s.',
				$version,
				$suggestedVersion
			);
		}

		return sprintf(
			'API version %s will be removed soon. Please upgrade to a supported API version.',
			$version
		);
	}

	private function retiredVersionMessage(string $version, ?string $suggestedVersion): string
	{
		if ($suggestedVersion !== null) {
			return sprintf(
				'API version %s has been retired and is no longer supported. Please use API version %s.',
				$version,
				$suggestedVersion
			);
		}

		return sprintf(
			'API version %s has been retired and is no longer supported.',
			$version
		);
	}

	private function normalizeVersion(string $version, string $setting): string
	{
		$version = trim($version);

		if (!preg_match(self::VERSION_PATTERN, $version)) {
			throw new InvalidArgumentException(
				$setting . ' contains an invalid version: ' . $version . '. Use strings such as 1, 2.0, or 3.0.1.'
			);
		}

		return $version;
	}

	/**
	 * Builds API version metadata for the response.
	 *
	 * @param array{
	 *     request_version: ?string,
	 *     version: ?string,
	 *     state: string,
	 *     message: ?string,
	 *     suggested_version: ?string
	 * } $versionContext
	 *
	 * @return ?array API metadata, or null when versioning is disabled.
	 */
	private function buildAPIInfo(array $versionContext): ?array
	{
		if ($versionContext['state'] === 'disabled') {
			return null;
		}
		
		$apiInfo = [
			'version_served'     => $versionContext['version'],
			'version_requested'  => $versionContext['request_version']
		];
		
		if ($versionContext['state'] === HatiAPI::VERSION_DEPRECATED) {
			if ($versionContext['suggested_version'] !== null) {
				$apiInfo['suggested_version'] = $versionContext['suggested_version'];
			}
			
			$apiInfo['message'] = $versionContext['message'];
		}

		return $apiInfo;
	}
	
	private function normalizeMethods(mixed $methods): array
	{
		if (empty($methods)) {
			Trunk::http500('API-Registry: API must define a request method');
		}
		
		if (is_string($methods)) {
			$methods = [$methods];
		}
		
		if (!is_array($methods)) {
			Trunk::http500('API-Registry: API request method must be a string or array');
		}
		
		$out = [];
		
		foreach ($methods as $method) {
			if (!is_string($method)) {
				Trunk::http500('API-Registry: API request method must be a string');
			}
			
			$method = strtoupper(trim($method));
			
			if (!in_array($method, self::SUPPORTED_METHODS, true)) {
				Trunk::http500('API-Registry: API request method must be one of: ' . implode(', ', self::SUPPORTED_METHODS));
			}
			
			$out[] = $method;
		}
		
		return array_values(array_unique($out));
	}
	
	private function normalizeExtensions(string $handlerClass, mixed $extensions): array
	{
		if (empty($extensions)) {
			return [];
		}
		
		if (is_string($extensions)) {
			$extensions = [$extensions];
		}
		
		if (!is_array($extensions)) {
			Trunk::http500('API-Registry: Extension must be a string or array');
		}
		
		$map = [];
		
		foreach ($extensions as $extension) {
			if (!is_string($extension)) {
				Trunk::http500('API-Registry: Extension must be a string');
			}
			
			$endpoint = trim($extension, '/');
			
			if ($endpoint === '') {
				Trunk::http500('API-Registry: Extension cannot be empty');
			}
			
			if (str_contains($endpoint, '/')) {
				Trunk::http500('API-Registry: Extension must be a single path segment: ' . $endpoint);
			}
			
			$method = str_contains($endpoint, '-')
				? Text::toCamelCase($endpoint)
				: $endpoint;
			
			if (!method_exists($handlerClass, $method)) {
				Trunk::http500("API-Registry: Extension method is missing: $handlerClass::$method()");
			}
			
			try {
				$reflection = new ReflectionMethod($handlerClass, $method);
			} catch (ReflectionException $e) {
				Trunk::http500('API-Registry: Failed to register API: ' . $e->getMessage());
			}
			
			if (!$reflection->isPublic()) {
				Trunk::http500("API-Registry: Extension method must be public: $handlerClass::$method()");
			}
			
			$map[$endpoint] = $method;
		}
		
		return $map;
	}
	
	private function normalizeRequest(array $request): array
	{
		[$api, $apiQueryParams] = $this->splitApiAndQuery($request['api'] ?? '');
		
		if ($api === '') {
			Trunk::http400(
				'Bad request',
				'INVALID_REQUEST'
			);
		}
		
		$method = strtoupper(trim((string) ($request['method'] ?? '')));
		
		if (!in_array($method, self::SUPPORTED_METHODS, true)) {
			Trunk::http405(
				'Unacceptable request method',
				'METHOD_NOT_ALLOWED'
			);
		}
		
		$params = $request['params'] ?? [];
		$headers = $request['headers'] ?? [];
		$cookies = $request['cookies'] ?? [];
		
		if (!is_array($params)) {
			Trunk::http400(
				'Invalid request params',
				'INVALID_REQUEST_PARAMS'
			);
		}
		
		if (!is_array($headers)) {
			Trunk::http400(
				'Invalid request headers',
				'INVALID_REQUEST_HEADERS'
			);
		}
		
		if (!is_array($cookies)) {
			Trunk::http400(
				'Invalid request cookies',
				'INVALID_REQUEST_COOKIES'
			);
		}
		
		// Query params embedded in API path are supported for internal calls/tests.
		// Explicit params win over query-string params.
		$params = array_merge($apiQueryParams, $params);
		
		return [
			'method' => $method,
			'api' => $api,
			'params' => $params,
			'headers' => $headers,
			'cookies' => $cookies,
			'body' => $request['body'] ?? null,
			'raw_body' => $request['raw_body'] ?? null
		];
	}
	
	private function normalizePath(mixed $path): string
	{
		if (!is_string($path)) {
			return '';
		}
		
		$path = trim($path);
		$path = explode('?', $path, 2)[0];
		$path = trim($path, '/');
		$path = preg_replace('#/+#', '/', $path);
		
		return $path ?? '';
	}
	
	private function nativeRequest(): array
	{
		if (Util::isCLI()) {
			return [
				'method' 	=> null,
				'api' 		=> null,
				'params' 	=> [],
				'headers' 	=> [],
				'cookies' 	=> [],
				'body' 		=> null,
				'raw_body' 	=> null,
			];
		}
		
		$params = $_GET ?? [];
		$api = $params['api'] ?? null;
		unset($params['api']);
		
		$rawBody = file_get_contents('php://input');
		
		return [
			'method' => Request::method(),
			'api' => $api,
			'params' => $params,
			'headers' => $this->nativeHeaders(),
			'cookies' => $_COOKIE ?? [],
			'body' => null,
			'raw_body' => $rawBody === false ? null : $rawBody
		];
	}
	
	private function nativeHeaders(): array
	{
		if (function_exists('getallheaders')) {
			$headers = getallheaders();
			
			return is_array($headers) ? $headers : [];
		}
		
		$headers = [];
		
		foreach ($_SERVER ?? [] as $key => $value) {
			if (str_starts_with($key, 'HTTP_')) {
				$name = substr($key, 5);
				$name = str_replace('_', '-', strtolower($name));
				$name = str_replace(' ', '-', ucwords(str_replace('-', ' ', $name)));
				
				$headers[$name] = $value;
			}
		}
		
		return $headers;
	}
	
	private function matchRoute(string $path): ?array
	{
		$routes = $this->apis;
		
		uksort($routes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
		
		foreach ($routes as $routePath => $route) {
			if ($this->pathMatches($path, $routePath)) {
				return $route;
			}
		}
		
		return null;
	}
	
	private function pathMatches(string $path, string $routePath): bool
	{
		return $path === $routePath || str_starts_with($path, $routePath . '/');
	}
	
	private function extraSegments(string $path, string $routePath): array
	{
		if ($path === $routePath) {
			return [];
		}
		
		$extra = trim(substr($path, strlen($routePath)), '/');
		
		if ($extra === '') {
			return [];
		}
		
		return explode('/', $extra);
	}
	
	private function resolveTarget(array $route, array $segments, string $httpMethod): array
	{
		$firstSegment = $segments[0] ?? null;
		
		if ($firstSegment !== null && isset($route['extensions'][$firstSegment])) {
			return [
				'target' => $route['extensions'][$firstSegment],
				'auth_name' => $route['extensions'][$firstSegment],
				'args' => array_slice($segments, 1),
				'is_extension' => true
			];
		}
		
		if (!in_array($httpMethod, $route['methods'], true)) {
			Trunk::http405(
				'Unacceptable request method',
				'METHOD_NOT_ALLOWED'
			);
		}
		
		return [
			'target' => strtolower($httpMethod),
			'auth_name' => $httpMethod,
			'args' => $segments,
			'is_extension' => false
		];
	}
	
	/**
	 * Converts a Trunk into the final API response.
	 *
	 * Trunks already finalized by Response::reply() are returned as-is.
	 * Raw Trunks are rebuilt through Response so Hati response metadata,
	 * including API version information, is preserved.
	 */
	private function handleTrunk(Trunk $e, ?array $apiInfo = null): array
	{
		if ($e->body !== null) {
			return $e->toArray();
		}
		
		try {
			$response = $this->createResponse($apiInfo);
			
			$response
				->httpStatus($e->httpStatusCode)
				->reply(
					$e->msg,
					$e->status,
					$e->responseCode,
					$e->headers,
					$e->cookies
				);
		} catch (Trunk $response) {
			return $response->toArray();
		} catch (Throwable $failure) {
			return $this->internalError($failure, $apiInfo);
		}
	}
	
	private function internalError(Throwable $e, ?array $apiInfo = null): array
	{
		if ($e instanceof ResponseHookException) {
			return $this->internalErrorWithoutHooks($e, $apiInfo);
		}
		
		$msg = $this->debug ? self::getFullErrorMsg($e) : 'Internal server error';
		
		try {
			$response = $this->createResponse($apiInfo);
			
			$response->error(500, $msg, 'INTERNAL_ERROR');
		} catch (Trunk $trunk) {
			return $trunk->toArray();
		} catch (Throwable $failure) {
			return $this->internalErrorWithoutHooks($failure, $apiInfo);
		}
	}
	
	/**
	 * Builds an emergency error response without application hooks.
	 */
	private function internalErrorWithoutHooks(Throwable $e, ?array $apiInfo = null): array
	{
		if ($e instanceof ResponseHookException) {
			$e = $e->getPrevious() ?? $e;
		}
		
		$msg = $this->debug ? self::getFullErrorMsg($e) : 'Internal server error';
		
		try {
			$response = new Response($this->responseCastBehavior, $apiInfo);
			
			if ($this->autoCastExclusions !== []) {
				$response->addAutoCastExclusions($this->autoCastExclusions);
			}
			
			$response->error(500, $msg, 'INTERNAL_ERROR');
		} catch (Trunk $trunk) {
			return $trunk->toArray();
		}
	}
	
	private function createAPI(string $handlerClass): HatiAPI
	{
		$api = new $handlerClass();
		
		if (!$api instanceof HatiAPI) {
			Trunk::http500('Unsupported API implementation');
		}
		
		return $api;
	}
	
	private function splitApiAndQuery(mixed $api): array
	{
		if (!is_string($api)) {
			return ['', []];
		}
		
		$api = trim($api);
		
		[$path, $queryString] = array_pad(explode('?', $api, 2), 2, '');
		
		$queryParams = [];
		
		if ($queryString !== '') {
			parse_str($queryString, $queryParams);
		}
		
		return [
			$this->normalizePath($path),
			$queryParams
		];
	}
	
	private function createResponse(?array $apiInfo = null): Response
	{
		$response = new Response($this->responseCastBehavior, $apiInfo);
		
		if ($this->autoCastExclusions !== []) {
			$response->addAutoCastExclusions($this->autoCastExclusions);
		}
		
		foreach ($this->responseHooks as $hook) {
			$response->addResponseHook($hook);
		}
		
		return $response;
	}
	
}
