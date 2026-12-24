<?php
/**
 * HTTP transport contract for the X API client.
 *
 * @package WPXA
 */

namespace WPXA\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Injectable HTTP layer so unit tests and Playground E2E can mock X cleanly.
 */
interface Http_Transport {

	/**
	 * Perform an HTTP request.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $url     Absolute URL.
	 * @param array<string,string> $headers Request headers.
	 * @param string|null          $body    Raw body or null.
	 * @return array{status:int,headers:array<string,string>,body:string}|\WP_Error
	 */
	public function request( string $method, string $url, array $headers = array(), ?string $body = null );
}
