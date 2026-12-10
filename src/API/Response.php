<?php

namespace Hati\API;

use Hati\Trunk;
use InvalidArgumentException;
use Throwable;

/**
 * Builds a buffered, transport-independent API response.
 *
 * Response stores output data, headers, cookies, and HTTP status code.
 * It does not emit anything directly. Calling reply() finalizes the body
 * and throws Trunk for the top-level handler/emitter.
 *
 * Casting:
 * - CAST_NONE preserves original PHP types without conversion.
 * - CAST_AUTO intelligently converts numeric-looking strings.
 * - A null or omitted $castAs inherits the configured response policy.
 * - Explicit casting overrides the configured response policy.
 * - Map methods support per-field casting through $castMap.
 * - Array values are cast recursively; nulls remain null.
 * - Custom auto-cast exclusions match field names case-insensitively.
 * - Exclusions extend built-in protections and do not affect explicit casts.
 */
class Response
{

	// constants that represent response status of the API execution
	public const string ERROR 	= 'ERROR';
	public const string WARNING = 'WARNING';
	public const string SUCCESS = 'SUCCESS';
	public const string INFO 	= 'INFO';
	
	public const array STATUSES = [self::ERROR, self::WARNING, self::SUCCESS, self::INFO];
	
	// Response value casting policies
	public const string CAST_NONE = 'none';
	public const string CAST_AUTO = 'auto';

	// Explicit per-field casting types
	public const string CAST_INT = 'int';
	public const string CAST_FLOAT = 'float';
	public const string CAST_BOOL = 'bool';
	public const string CAST_STRING = 'string';

	// buffer for JSON output
	private array $output = [];
	
	/**
	 * Extra metadata to include inside the response object.
	 */
	private array $meta = [];
	
	/**
	 * Hooks executed immediately before the response is finalized.
	 *
	 * @var callable[]
	 */
	private array $responseHooks = [];
	
	/**
	 * Hati-owned API metadata.
	 */
	private readonly ?array $apiInfo;
	
	private Trunk $trunk;
	
	private string $castBehavior = self::CAST_NONE;
	
	/** @var string[] */
	private array $autoCastExclusions = [];
	
	/**
	 * Creates a response with HTTP 200, SUCCESS status, and the given casting policy.
	 *
	 * @param string $castBehavior CAST_NONE or CAST_AUTO.
	 * @param ?array $apiInfo Hati-owned API metadata.
	 */
	public function __construct(string $castBehavior = self::CAST_NONE, ?array $apiInfo = null)
	{
		$this->trunk 	= new Trunk(msg: '', httpStatusCode: 200, status: self::SUCCESS);
		$this->apiInfo  = $apiInfo;
		
		$this->setAutoCasting($castBehavior);
	}
	
	/**
	 * Resets the response to its initial mutable state.
	 *
	 * Output data, metadata, headers, cookies, message, code, status, and HTTP
	 * status are reset. Constructor configuration and registered response hooks
	 * are preserved.
	 */
	public function reset(): Response
	{
		$this->output 	= [];
		$this->meta 	= [];
		$this->trunk 	= new Trunk(msg: '', httpStatusCode: 200, status: self::SUCCESS);
		return $this;
	}
	
	/**
	 * Adds or replaces a top-level value.
	 *
	 * If $castAs is null, the object casting policy is used.
	 *
	 * @param string $key Top-level output key.
	 * @param mixed $value Value to store.
	 * @param ?string $castAs Optional cast override.
	 */
	public function add(string $key, mixed $value, ?string $castAs = null): Response
	{
		$this->output[$key] = $this->castValue($value, $castAs, $key);
		
		return $this;
	}
	
	/**
	 * Appends one item to a top-level array.
	 *
	 * If the array does not exist, it is created. Array/map values are appended
	 * as one item, not expanded.
	 *
	 * @param string $arrKey Top-level array key.
	 * @param mixed $val Item to append.
	 * @param ?string $castAs Optional cast override.
	 */
	public function addToArray(string $arrKey, mixed $val, ?string $castAs = null): Response
	{
		// first define the array with given key if we don't have already
		$this->addKey($arrKey);
		if (!is_array($this->output[$arrKey])) $this->output[$arrKey] = [];
		
		// add the passed value as ONE array item
		$this->addToArr($arrKey, $val, $castAs);
		
		return $this;
	}
	
	/**
	 * Copies map/object properties to the top-level output.
	 *
	 * Existing keys are overwritten. $castMap may define per-field cast rules.
	 * Fields missing from $castMap use the object casting policy.
	 *
	 * @param array|object $map Source map/object.
	 * @param array<string|int, string>|null $castMap Optional field cast rules.
	 */
	public function addFromMap(array|object $map, ?array $castMap = null): Response
	{
		$this->checkMap($map);
		
		foreach ($map as $key => $value) {
			$castAs = $castMap === null ? null : $this->getMapCastType($castMap, $key);
			$this->add((string) $key, $value, $castAs);
		}
		
		return $this;
	}
	
	/**
	 * Adds or replaces one property inside a nested object.
	 *
	 * If the nested object does not exist, it is created.
	 *
	 * @param string $mapKey Top-level object key.
	 * @param string $key Nested property key.
	 * @param mixed $val Value to store.
	 * @param ?string $castAs Optional cast override.
	 */
	public function addToMap(string $mapKey, string $key, mixed $val, ?string $castAs = null): Response
	{
		$this->addKey($mapKey);
		if ($this->output[$mapKey] == null) $this->output[$mapKey] = [];
		$this->output[$mapKey][$key] = $this->castValue($val, $castAs, $key);
		
		return $this;
	}
	
	/**
	 * Copies map/object properties into a nested object.
	 *
	 * Existing nested keys are overwritten. $castMap may define per-field cast rules.
	 * Fields missing from $castMap use the object casting policy.
	 *
	 * @param string $mapKey Top-level object key.
	 * @param array|object $map Source map/object.
	 * @param array<string|int, string>|null $castMap Optional field cast rules.
	 */
	public function addMapToMap(string $mapKey, array|object $map, ?array $castMap = null): Response
	{
		$this->checkMap($map);
		
		foreach ($map as $key => $value) {
			$castAs = $castMap === null ? null : $this->getMapCastType($castMap, $key);
			$this->addToMap($mapKey, (string) $key, $value, $castAs);
		}
		
		return $this;
	}
	
	/**
	 * Adds or replaces metadata in the response object.
	 *
	 * The keys `status`, `code`, `msg`, and `api` are reserved by Hati.
	 *
	 * @param string $key Metadata key.
	 * @param mixed $value Metadata value.
	 * @return Response
	 */
	public function addMeta(string $key, mixed $value): Response
	{
		if (in_array($key, ['status', 'code', 'msg', 'api'], true)) {
			throw new InvalidArgumentException("Response key '$key' is reserved by Hati.");
		}
		
		$this->meta[$key] = $value;
		
		return $this;
	}
	
	/**
	 * Registers a hook that runs immediately before the response is finalized.
	 *
	 * The hook receives this Response instance and may inspect or modify
	 * response data, metadata, headers, cookies, or HTTP status.
	 *
	 * Hooks survive reset() and execute in registration order.
	 *
	 * A response hook must not finalize the response by calling reply(),
	 * error(), warning(), success(), or info().
	 *
	 * @param callable(Response): void $hook
	 */
	public function addResponseHook(callable $hook): Response
	{
		$this->responseHooks[] = $hook;
		return $this;
	}
	
	/**
	 * Sets the HTTP status code.
	 *
	 * @throws InvalidArgumentException If the code is outside 100-599.
	 */
	public function httpStatus(int $code): Response
	{
		if ($code < 100 || $code > 599) {
			throw new InvalidArgumentException('Invalid HTTP status code.');
		}
		
		$this->trunk->httpStatusCode = $code;
		
		return $this;
	}
	
	public function getHttpStatus(): int
	{
		return $this->trunk->httpStatusCode;
	}
	
	public function addHeader(string $name, string $value): Response
	{
		$this->trunk->addHeader($name, $value);
		return $this;
	}
	
	public function addHeaders(array $headers): Response
	{
		$this->trunk->addHeaders($headers);
		return $this;
	}
	
	public function getHeaders(): array
	{
		return $this->trunk->getHeaders();
	}
	
	public function getCookies(): array
	{
		return $this->trunk->getCookies();
	}
	
	public function getOutput(): array
	{
		return $this->output;
	}
	
	public function getMeta(): array
	{
		return $this->meta;
	}
	
	public function getStatus(): string
	{
		return $this->trunk->status;
	}
	
	public function getResponseCode(): ?string
	{
		return $this->trunk->responseCode;
	}
	
	public function getMsg(): mixed
	{
		return $this->trunk->msg;
	}
	
	public function addCookie(string $name, mixed $value, int $expire = 0, bool $secure = true, bool $httpOnly = true, string $path = '/', string $domain = '', string $sameSite = 'Strict'): Response
	{
		$this->trunk->addCookie($name, $value, $expire, $secure, $httpOnly, $path, $domain, $sameSite);
		return $this;
	}
	
	public function addCookies(array $cookies): Response
	{
		$this->trunk->addCookies($cookies);
		return $this;
	}
	
	public function toArray(): array
	{
		$this->trunk->body = $this->output;
		return $this->trunk->toArray();
	}
	
	/**
	 * Sends an error response.
	 */
	public function error(
		int $httpStatus,
		string $msg,
		?string $code,
		bool $reset = false
	): never
	{
		if ($reset) {
			$this->reset();
		}
		
		$this
			->httpStatus($httpStatus)
			->reply($msg, self::ERROR, $code);
	}
	
	/**
	 * Sends a warning response.
	 */
	public function warning(int $httpStatus, string $msg, ?string $code, bool $reset = false): never
	{
		if ($reset) {
			$this->reset();
		}
		
		$this
			->httpStatus($httpStatus)
			->reply($msg, self::WARNING, $code);
	}
	
	/**
	 * Sends a success response.
	 */
	public function success(int $httpStatus, string $msg, ?string $code, bool $reset = false): never
	{
		if ($reset) {
			$this->reset();
		}
		
		$this
			->httpStatus($httpStatus)
			->reply($msg, self::SUCCESS, $code);
	}
	
	/**
	 * Sends an informational response.
	 */
	public function info(int $httpStatus, string $msg, ?string $code, bool $reset = false): never
	{
		if ($reset) {
			$this->reset();
		}
		
		$this
			->httpStatus($httpStatus)
			->reply($msg, self::INFO, $code);
	}
	
	/**
	 * Finalizes and sends the response.
	 *
	 * @param mixed $msg Human-readable response message.
	 * @param string $status Response status.
	 * @param ?string $code Optional machine-readable response code.
	 * @param ?array $headers HTTP headers to add.
	 * @param ?array $cookies Cookies to add.
	 */
	public function reply(
		mixed $msg = '',
		string $status = self::SUCCESS,
		?string $code = null,
		?array $headers = null,
		?array $cookies = null
	): never
	{
		if (!in_array($status, self::STATUSES, true)) {
			throw new InvalidArgumentException(
				'Invalid response status. Expected one of: ' . implode(', ', self::STATUSES)
			);
		}
		
		/*
		 * Establish the final response state first so hooks can inspect it.
		 */
		$this->trunk->msg = $msg;
		$this->trunk->status = $status;
		$this->trunk->responseCode = $code;
		
		if (!empty($headers)) {
			$this->addHeaders($headers);
		}
		
		if (!empty($cookies)) {
			$this->addCookies($cookies);
		}
		
		/*
		 * Final application interception point.
		 */
		$this->runResponseHooks();
	
		$response = $this->trunk->responseObject();
		
		foreach ($this->meta as $key => $value) {
			$response[$key] = $value;
		}
		
		if ($this->apiInfo !== null) {
			$response['api'] = $this->apiInfo;
		}
		
		$this->output['response'] = $response;
		$this->trunk->body = $this->output;
		
		throw $this->trunk;
	}
	
	/**
	 * Sets the object-level casting policy.
	 *
	 * Only CAST_NONE and CAST_AUTO are allowed. Explicit scalar casts are
	 * per-value rules, not response-wide policies.
	 *
	 * @throws InvalidArgumentException If the policy is invalid.
	 */
	public function setAutoCasting(string $castBehavior): Response
	{
		if (!in_array($castBehavior, [self::CAST_NONE, self::CAST_AUTO], true)) {
			throw new InvalidArgumentException('Invalid response cast behavior.');
		}
		
		$this->castBehavior = $castBehavior;
		
		return $this;
	}
	
	public function getAutoCasting(): string
	{
		return $this->castBehavior;
	}
	
	/**
	 * Adds case-insensitive field names excluded from automatic casting.
	 *
	 * Exclusions are additive and affect subsequent automatic casting only.
	 * Explicit casting overrides remain unaffected.
	 *
	 * @param string[] $fields Field names to exclude.
	 */
	public function addAutoCastExclusions(array $fields): Response
	{
		$fields = self::normalizeAutoCastExclusions($fields);
		
		$this->autoCastExclusions = array_values(array_unique([
			...$this->autoCastExclusions,
			...$fields
		]));
		
		return $this;
	}
	
	/**
	 * Normalizes custom auto-casting exclusion field names.
	 *
	 * @internal Shared by Response and HatiAPIHandler.
	 * @param string[] $fields
	 * @return string[]
	 */
	public static function normalizeAutoCastExclusions(array $fields): array
	{
		$normalized = [];
		
		foreach ($fields as $field) {
			if (!is_string($field) || trim($field) === '') {
				throw new InvalidArgumentException('Auto-cast exclusion fields must be non-empty strings.');
			}
			
			$normalized[] = strtolower($field);
		}
		
		return array_values(array_unique($normalized));
	}
	
	private function addKey(string $key): void
	{
		if (!array_key_exists($key, $this->output)) $this->output[$key] = null;
	}
	
	/**
	 * This method checks whether a value is either a map of array or object. If not then
	 * it throw an InvalidArgumentException.
	 *
	 * @param mixed $val The value which has to be a map
	 * @return void
	 * */
	private function checkMap(mixed $val): void
	{
		if (!is_object($val) && !is_array($val))
			throw new InvalidArgumentException('The value has to be a map of either array or object.');
	}
	
	private function addToArr(string $arrKey, mixed $val, ?string $castAs = null): void
	{
		$this->output[$arrKey][] = $this->castValue($val, $castAs, $arrKey);
	}
	
	private function castValue(mixed $value, ?string $castAs = null, ?string $key = null): mixed
	{
		$castAs ??= $this->castBehavior;
		
		return match ($castAs) {
			self::CAST_NONE => $value,
			self::CAST_AUTO => $this->autoCastValue($value, $key),
			self::CAST_INT => $this->castDeep($value, fn(mixed $v): ?int => $v === null ? null : (int) $v),
			self::CAST_FLOAT => $this->castDeep($value, fn(mixed $v): ?float => $v === null ? null : (float) $v),
			self::CAST_BOOL => $this->castDeep($value, fn(mixed $v): ?bool => $this->castBool($v)),
			self::CAST_STRING => $this->castDeep($value, fn(mixed $v): ?string => $v === null ? null : (string) $v),
			default => throw new InvalidArgumentException('Invalid response cast type.'),
		};
	}
	
	private function castDeep(mixed $value, callable $caster): mixed
	{
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$value[$k] = $this->castDeep($v, $caster);
			}
			
			return $value;
		}
		
		if (is_object($value)) {
			return $value;
		}
		
		return $caster($value);
	}
	
	private function autoCastValue(mixed $value, ?string $key = null): mixed
	{
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$value[$k] = $this->autoCastValue($v, is_string($k) ? $k : null);
			}
			
			return $value;
		}
		
		if (!is_string($value)) {
			return $value;
		}
		
		$raw = $value;
		$value = trim($value);
		
		if ($value === '') {
			return $raw;
		}
		
		// Preserve application-defined text fields.
		if ($key !== null && in_array(strtolower($key), $this->autoCastExclusions, true)) {
			return $raw;
		}
		
		// Keep common numeric-looking string fields safe.
		if ($key !== null && preg_match('/(?:phone|mobile|postcode|zipcode|zip|code|otp|pin|token|secret|password|hash|uuid|slug)$/i', $key)) {
			return $raw;
		}
		
		// Safe integer. No leading zero except "0".
		if (preg_match('/^-?(?:0|[1-9][0-9]*)$/', $value)) {
			$int = filter_var($value, FILTER_VALIDATE_INT);
			return $int === false ? $raw : $int;
		}
		
		// Conservative decimal float. No exponent notation.
		if (preg_match('/^-?(?:0|[1-9][0-9]*)\.[0-9]+$/', $value)) {
			return (float) $value;
		}
		
		return $raw;
	}
	
	private function castBool(mixed $value): ?bool
	{
		if ($value === null) {
			return null;
		}
		
		if (is_bool($value)) {
			return $value;
		}
		
		if (is_int($value) || is_float($value)) {
			return $value != 0;
		}
		
		if (is_string($value)) {
			return match (strtolower(trim($value))) {
				'0', 'false', 'no', 'off', '' => false,
				default => true,
			};
		}
		
		return (bool) $value;
	}
	
	private function getMapCastType(array $castMap, string|int $key): ?string
	{
		return array_key_exists($key, $castMap) ? $castMap[$key] : null;
	}
	
	private function runResponseHooks(): void
	{
		try {
			foreach ($this->responseHooks as $hook) {
				$hook($this);
			}
		} catch (Throwable $e) {
			throw new ResponseHookException('Response hook execution failed', 0, $e);
		}
	}
	
}
