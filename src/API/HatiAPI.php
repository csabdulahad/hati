<?php

namespace Hati\API;

use Hati\Trunk;
use Hati\Util\Arr;
use Hati\Util\Text;
use InvalidArgumentException;

/**
 * An abstract implementation for APIs. Hati APIs must implement this class so that
 * the Hati API handler can invoke correct methods to server the API request.
 * It provides command useful methods needed while writing API implementations.
 *
 * API classes may be namespaced and should be registered with their fully qualified class name.
 *
 * */

abstract class HatiAPI
{

	public const string VERSION_ACTIVE 	= 'active';
	public const string VERSION_DEPRECATED = 'deprecated';
	public const string VERSION_RETIRED 	= 'retired';

	/** Stores the parsed and raw body of the current API invocation. */
	private array $reqBody = [
		'json' => null,
		'raw' => null
	];
	
	/** Application-defined context for the current API invocation. */
	private readonly ?object $context;

	/** Array containing headers came with the request */
	protected array $headers = [];
	
	/** Array containing cookies came with the request */
	protected array $cookies = [];

	/** Array containing segments after the API path */
	protected array $args = [];

	/** Array containing query parameters in the API URL */
	protected array $params = [];

	/** No authentication for API methods */
	private array $noAuthFor = [];
	
	/** Tell which HTTP verb the API is handling */
	private string $requestMethod = '';

	/** API version requested in the URL. Null when handler versioning is disabled. */
	public readonly ?string $requestedApiVersion;

	/** API version selected to serve the request. Null when handler versioning is disabled. */
	public readonly ?string $apiVersion;

	/**
	 * Initialize the API with necessary stuff. Any API that needs to be public,
	 * you can do so by calling {@link openAccess()} in {@link publicMethod()} method.
	 * Additionally, any query parameters & API path segments are accessible in
	 * this method using {@link args()} & {@link queryParams()}
	 * */
	public function init(): void
	{

	}

	/**
	 * Any authentication method that API requires to check. You don't need to
	 * call this method manually. {@link HatiAPIHandler} invokes this method
	 * behind the scene.
	 *
	 * Authentication check can be bypassed for any API serving method. Call
	 * {@link openAccess()} method in {@link publicMethod()} method.
	 *
	 * @param string $method Which method it is invoked for
	 * @param Response $res Response object for building the API response.
	 * */
	public function authenticate(string $method, Response $res): void
	{

	}

	/**
	 * Register any method which you want to make public.
	 * To register a method, call {@link openAccess()}.
	 * */
	public function publicMethod(): void
	{

	}

	/**
	 * Whitelist any API method, that can be accessed without authentication.
	 * HatiAPIHandler calls publicMethod() before authentication, allowing APIs
	 * to mark selected methods as public using openAccess().
	 *
	 * @param string|array $method HTTP verbs such as GET, POST, PUT, PATCH, DELETE
	 * or any extension function
	 * */
	protected function openAccess(string|array ...$method): void
	{
		$methods = Arr::varargsAsArray($method);
		
		foreach ($methods as $m) {
			if (!is_string($m)) {
				continue;
			}
			
			$m = trim($m);
			
			if ($m === '') {
				continue;
			}
			
			$m = str_contains($m, '-') ? Text::toCamelCase($m) : $m;
			
			$upper = strtoupper($m);
			
			if (in_array($upper, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
				$m = $upper;
			}
			
			$this->noAuthFor[] = $m;
		}
		
		$this->noAuthFor = array_values(array_unique($this->noAuthFor));
	}

	/**
	 * Indicates whether an API method is private or public.
	 *
	 * @param string $method The method to be checked whether it is private API method.
	 * @return true if the API method is private and requires authentication
	 * false if it is public/open-access
	 * */
	public function isPrivateMethod(string $method): bool
	{
		return !in_array($method, $this->noAuthFor, true);
	}

	/**
	 * Returns the request body supplied to the current API invocation.
	 *
	 * Supported formats are 'json' and 'raw'.
	 */
	protected final function requestBody(string $as = 'json'): mixed
	{
		if (!in_array($as, ['json', 'raw'], true)) {
			throw new InvalidArgumentException(
				'requestBody() format must be either json or raw'
			);
		}
		
		return $this->reqBody[$as];
	}

	/**
	 * Default handler method for GET request for the API.
	 * @param Response $res Response object for building the API response.
	 * */
	public function get(Response $res): void
	{
		Trunk::http501(
			'API is not implemented yet',
			'API_NOT_IMPLEMENTED'
		);
	}

	/**
	 * Default handler method for POST request for the API.
	 * @param Response $res Response object for building the API response.
	 * */
	public function post(Response $res): void
	{
		Trunk::http501(
			'API is not implemented yet',
			'API_NOT_IMPLEMENTED'
		);
	}

	/**
	 * Default handler method for PUT request for the API.
	 * @param Response $res Response object for building the API response.
	 * */
	public function put(Response $res): void
	{
		Trunk::http501(
			'API is not implemented yet',
			'API_NOT_IMPLEMENTED'
		);
	}

	/**
	 * Default handler method for PATCH request for the API.
	 * @param Response $res Response object for building the API response.
	 * */
	public function patch(Response $res): void
	{
		Trunk::http501(
			'API is not implemented yet',
			'API_NOT_IMPLEMENTED'
		);
	}

	/**
	 * Default handler method for DELETE request for the API.
	 * @param Response $res Response object for building the API response.
	 * */
	public function delete(Response $res): void
	{
		Trunk::http501(
			'API is not implemented yet',
			'API_NOT_IMPLEMENTED'
		);
	}

	/**
	 * Defines the version lifecycle for this API.
	 *
	 * Return null when the API is version-agnostic. Otherwise, return a map whose
	 * keys are API versions and values are VERSION_ACTIVE, VERSION_DEPRECATED,
	 * or VERSION_RETIRED.
	 *
	 * @return array<string, string>|null
	 */
	public function versionMap(): ?array
	{
		return null;
	}
	
	/**
	 * Returns the header value specified by the key.
	 *
	 * @param string $key the header key
	 * @param mixed $default if the header wasn't set in the request
	 * @return mixed the header value
	 * */
	public function header(string $key, mixed $default = null): mixed
	{
		$name = $this->findHeaderName($key);
		return $name === null ? $default : $this->headers[$name];
	}
	
	/**
	 * Returns whether a specified header was set in the request.
	 *
	 * @param string $key the header key
	 * @return bool true if the header key exists in the request, false otherwise.
	 * */
	public function headerSet(string $key): bool
	{
		return $this->findHeaderName($key) !== null;
	}
	
	public function cookie(string $key, mixed $default = null): mixed
	{
		return $this->cookies[$key] ?? $default;
	}
	
	/**
	 * Returns whether a specified cookie was set in the request.
	 *
	 * @param string $key the cookie key
	 * @return bool true if the cookie key exists in the request, false otherwise.
	 * */
	public function cookieSet(string $key): bool
	{
		return array_key_exists($key, $this->cookies);
	}

	/**
	 * Returns an array containing any segments found after the API path.
	 *
	 * @return array containing segments after in the API path
	 * */
	public function args(): array
	{
		return $this->args;
	}

	/**
	 * Returns an array containing any query parameters found in the
	 * request API URL.
	 *
	 * @return array containing query parameters in the URL
	 * */
	public function queryParams(): array
	{
		return $this->params;
	}

	/**
	 * Fetches a query parameter value from the request URL.
	 *
	 * @param string $key The query parameter key
	 * @param mixed $default Any value if the key doesn't exist
	 *
	 * @return mixed The value by the key from the query parameter
	 * */
	protected function param(string $key, mixed $default = null): mixed
	{
		return $this->queryParams()[$key] ?? $default;
	}

	/**
	 * Retrieves the segment value at the specified position in the arguments array.
	 * Default value is returned if the segment value is missing.
	 *
	 * @param int $pos The position in the arguments array to retrieve the value from.
	 * @param mixed $default The default value to return if the position is not set.
	 * @return mixed The value at the specified position in the arguments array, or the default value.
	 */
	protected function arg(int $pos, mixed $default = null): mixed
	{
		return $this->args()[$pos] ?? $default;
	}

	public function setHeaders(array $headers): void
	{
		$this->headers = $headers;
	}
	
	public function setCookies(array $cookies): void
	{
		$this->cookies = $cookies;
	}

	public function setArgs(array $args): void
	{
		$this->args = $args;
	}

	public function setParams(array $params): void
	{
		$this->params = $params;
	}
	
	public function setRequestMethod(string $method): void
	{
		$this->requestMethod = strtoupper(trim($method));
	}
	
	/**
	 * Assigns the requested and resolved API versions once before the API lifecycle starts.
	 *
	 * This is an internal handler hook. API implementations should read
	 * {@link $requestedApiVersion}, {@link $apiVersion}, or their getter methods
	 * instead of invoking it.
	 */
	public final function setAPIVersions(?string $requestedVersion, ?string $resolvedVersion): void
	{
		$this->requestedApiVersion = $requestedVersion;
		$this->apiVersion = $resolvedVersion;
	}
	
	public function setBody(mixed $body): void
	{
		$this->reqBody['json'] = $body;
	}
	
	public function setRawBody(?string $rawBody): void
	{
		$this->reqBody['raw'] = $rawBody;
	}
	
	/**
	 * Assigns the application-defined execution context.
	 * Called by the API handler during initialization.
	 */
	public final function setContext(?object $context): void
	{
		$this->context = $context;
	}
	
	/**
	 * Returns the context supplied to the current API invocation.
	 */
	protected final function context(): ?object
	{
		return $this->context ?? null;
	}
	
	public function requestMethod(): string
	{
		return $this->requestMethod;
	}
	
	/**
	 * Checks whether the current request uses one of the given HTTP methods.
	 *
	 * @param string|array $methods HTTP method or methods to check.
	 * @return bool True when the current request method matches.
	 */
	protected function isMethod(string|array $methods): bool
	{
		if (is_string($methods)) {
			$methods = [$methods];
		}
		
		$methods = array_map(
			static fn(string $method): string => strtoupper(trim($method)),
			$methods
		);
		
		return in_array($this->requestMethod, $methods, true);
	}
	
	/**
	 * Checks whether the current HTTP request uses GET.
	 *
	 * @return bool True when the request method is GET.
	 */
	protected function isGetRequest(): bool
	{
		return $this->isMethod('GET');
	}
	
	/**
	 * Checks whether the current HTTP request uses POST.
	 *
	 * @return bool True when the request method is POST.
	 */
	protected function isPostRequest(): bool
	{
		return $this->isMethod('POST');
	}
	
	/**
	 * Checks whether the current HTTP request uses PUT.
	 *
	 * @return bool True when the request method is PUT.
	 */
	protected function isPutRequest(): bool
	{
		return $this->isMethod('PUT');
	}
	
	/**
	 * Checks whether the current HTTP request uses PATCH.
	 *
	 * @return bool True when the request method is PATCH.
	 */
	protected function isPatchRequest(): bool
	{
		return $this->isMethod('PATCH');
	}
	
	/**
	 * Checks whether the current HTTP request uses DELETE.
	 *
	 * @return bool True when the request method is DELETE.
	 */
	protected function isDeleteRequest(): bool
	{
		return $this->isMethod('DELETE');
	}
	
	/**
	 * Requires the current request to use one of the given HTTP methods.
	 *
	 * Throws an HTTP 405 response when the current request method does not match.
	 *
	 * @param string|array $methods Allowed HTTP method or methods.
	 * @param string $msg Error message returned for an unsupported method.
	 */
	protected function requireMethod(string|array $methods, string $msg = 'Unacceptable request method'): void
	{
		if (!$this->isMethod($methods)) {
			Trunk::http405(
				$msg,
				'METHOD_NOT_ALLOWED'
			);
		}
	}
	
	private function findHeaderName(string $key): ?string
	{
		$key = strtolower(trim($key));
		
		foreach ($this->headers as $name => $_) {
			if (strtolower((string) $name) === $key) {
				return (string) $name;
			}
		}
		
		return null;
	}
	
}