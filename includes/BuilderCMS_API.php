<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

class BuilderCMS_API
{
	protected $apiUrl = 'https://buildercms.com/cms/'; 
	protected $apiKey = null;
	protected $apiUser = null;
	protected $communityId = null;
	

	public function __construct( $integrationSettings )
	{	
		$this->apiKey = $integrationSettings['apiKey'] ?? '';
		$this->apiUser = $integrationSettings['apiUser'] ?? '';	
		$this->communityId = $integrationSettings['clientID'] ?? '';	
	}
	
	/** 
	 * default parameters required for authenticating BuilderCMS API request
	 * @return array
	 */
	public function auth_params()
	{
		return [
			'Username'	=> $this->apiUser,
			'Password'	=> $this->apiKey,
			'CommunityNumber'	=> $this->communityId
		];
	}

	/**
	 * @param 	string 	$action API endpoint (e.g., 'CMSProspectImport')
	 * @param 	array 	$data	Request body
	 * @return 	array/mixed  Decoded JSON response body (array) or error message
	 */
	public function make_request( $action, $data = [] )
	{	
		if (empty($data)){
			return;
		}

		// Modern API using POST
		$apiEndpoint = 'CmsService.svc';

		// Add authentication parameters to data
		$data = array_merge($this->auth_params(), $data);

		// Build request URL
		$request_url = untrailingslashit( $this->apiUrl ) . '/' . $apiEndpoint . '/' . $action;
		
		// BuilderCMS uses POST with a JSON body: the spec wraps the prospect object in an array ([{...}])
		$args = array(
			'body'    => wp_json_encode([$data]),
			// The WCF operation uses a Raw body format: "application/json" is rejected
			// ("unrecognized http body format value 'Json'"), so send the JSON as plain text per the spec.
			'headers' => [
				'Content-Type' => 'text/plain'
			],
			'timeout' => 30
		);
		$response = wp_remote_post( $request_url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = $this->clean_body( wp_remote_retrieve_body( $response ) );
		if ( $code < 200 || $code >= 300 ) {
			// BuilderCMS rejections (e.g. "Dupe within 2 Hour") come back as HTTP 400 with the usual
			// [{"Success":"False","Message":"..."}] body. Hand that to parse_import_response() so the
			// log shows just the message instead of the raw JSON.
			$structured = json_decode( $body, true );
			if ( is_string( $structured ) ) {
				$structured = json_decode( $structured, true );
			}
			if ( is_array( $structured ) ) {
				$first = isset( $structured[0] ) && is_array( $structured[0] ) ? $structured[0] : $structured;
				if ( array_key_exists( 'Message', $first ) || array_key_exists( 'Success', $first ) ) {
					return $structured;
				}
			}

			return new \WP_Error( 'buildercms_http_' . $code, sprintf( 'BuilderCMS responded with HTTP %d. %s', $code, $this->readable_text( $body ) ) );
		}

		// Plain JSON string ("Successfully Imported") or an object wrapping it; fall back to the raw body
		$decoded = json_decode( $body, true );
		return $decoded === null ? $body : $decoded;
	}

	/**
	 * Interpret a CMSProspectImport response. BuilderCMS answers "Successfully Imported"
	 * on success, or "Error Message - Details" on failure (possibly nested in a wrapper object).
	 *
	 * @param mixed $response Return value of make_request()
	 * @return array [bool $success, string $message, bool $definitive_rejection (only when BuilderCMS refused the request)]
	 */
	public function parse_import_response( $response )
	{
		if ( is_wp_error( $response ) ) {
			return [ false, $response->get_error_message() ];
		}

		// The response can be JSON nested inside a JSON string, so unwrap strings that decode to arrays
		while ( is_string( $response ) && ( $inner = json_decode( $this->clean_body( $response ), true ) ) !== null && is_array( $inner ) ) {
			$response = $inner;
		}

		// Current endpoint format: [{"Success":"True","Message":"Customer Imported Successfully"}]
		$record = ( is_array( $response ) && isset( $response[0] ) && is_array( $response[0] ) ) ? $response[0] : $response;
		if ( is_array( $record ) ) {
			$record = array_change_key_case( $record, CASE_LOWER );
			if ( isset( $record['success'] ) ) {
				$ok = filter_var( $record['success'], FILTER_VALIDATE_BOOLEAN );
				$msg = isset( $record['message'] ) && is_scalar( $record['message'] ) ? (string) $record['message'] : '';
				// Third item: BuilderCMS understood the request and refused it (a structured Success=False reply),
				// so sending it again can't change the answer. Callers use it to stop futile retries.
				return [ $ok, $msg !== '' ? $msg : ( $ok ? 'Imported' : 'Import failed' ), ! $ok ];
			}
		}

		// Documented format: "Successfully Imported" or "Error Message - Details"
		$strings = [];
		if ( is_array( $response ) ) {
			array_walk_recursive( $response, function ( $v ) use ( &$strings ) {
				if ( is_scalar( $v ) ) {
					$strings[] = (string) $v;
				}
			} );
		} elseif ( is_scalar( $response ) ) {
			$strings[] = (string) $response;
		}
		$message = trim( implode( ' ', $strings ) );

		if ( stripos( $message, 'Successfully Imported' ) !== false ) {
			return [ true, $message ];
		}

		return [ false, $message !== '' ? $message : 'Empty response from BuilderCMS' ];
	}
	
	/**
	 * Test the provided API credentials by sending a test prospect
	 * BuilderCMS doesn't have a separate auth test endpoint
	 * 
	 * @access public
	 * @return bool
	 */
	public function auth_test()
	{	
		// BuilderCMS validates credentials on actual import requests
		// A simple validation is to check if required params are set
		if (empty($this->apiUser) || empty($this->apiKey) || empty($this->communityId)) {
			throw new \Exception( 'Missing required API credentials (Username, Password, or Community ID).' );
		}
		
		return true;
	}
	
	
	/**
	 * Import prospect data using either modern POST or legacy GET method
	 * Both methods use the same flat field structure from BuilderCMS documentation
	 * 
	 * @param array $data Contact data (flat structure with PascalCase fields)
	 * @param string $method 'POST' for modern API, 'GET' for legacy API
	 * @return array|WP_Error Response from API
	 */
	public function import_prospect($data, $method = 'POST')
	{
		if ($method === 'GET') {
			// Convert PascalCase to lowercase for legacy API
			$legacyData = array_change_key_case($this->clean_data($data, true), CASE_LOWER);
			return $this->import_prospect_legacy($legacyData);
		}
		
		// For POST modern API, send flat structure to CMSProspectImport endpoint
		return $this->make_request('CMSProspectImport', $this->clean_data($data));
	}
	


	/**
	 * LEGACY METHOD: Import contact using ProspectImport.aspx endpoint
	 * Uses GET requests with URL-encoded tilde-separated data.
	 * 
	 * @access public
	 * @param array $data Contact data in lowercase format (matching Elementor)
	 * @return array Response from BuilderCMS
	 */
	public function import_prospect_legacy( $data )
	{
		// Send GET request
		$response = wp_remote_get($this->build_legacy_url($data));
		
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// Return the raw body (an HTML page, not JSON); parse_legacy_response() looks for "ImportSuccessful"
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = $this->clean_body( wp_remote_retrieve_body( $response ) );
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'buildercms_http_' . $code, sprintf( 'BuilderCMS responded with HTTP %d. %s', $code, $this->readable_text( $body ) ) );
		}
		return $body;
	}

	/**
	 * Interpret a legacy ProspectImport.aspx response: BuilderCMS's page contains "ImportSuccessful"
	 * when the prospect was imported (see docs/BuilderCMS import info.md).
	 *
	 * @param mixed $response Return value of import_prospect_legacy()
	 * @return array [bool $success, string $message]
	 */
	public function parse_legacy_response( $response )
	{
		if ( is_wp_error( $response ) ) {
			return [ false, $response->get_error_message() ];
		}

		$body = is_scalar( $response ) ? (string) $response : '';
		if ( stripos( $body, 'ImportSuccessful' ) !== false ) {
			return [ true, 'ImportSuccessful' ];
		}

		$text = $this->readable_text( $body );
		return [ false, $text !== '' ? $text : 'Empty response from BuilderCMS' ];
	}

	/**
	 * Response body as clean text: ASP.NET/WCF often prefixes responses with a UTF-8 byte-order mark,
	 * which is invisible but makes json_decode() fail.
	 */
	protected function clean_body( $body )
	{
		return trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $body ) );
	}

	/**
	 * Reduce an HTML/text response to one readable line: no markup, extra whitespace or .NET stack trace.
	 */
	protected function readable_text( $body, $max = 2000 )
	{
		$text = trim( preg_replace( '/\s+/', ' ', html_entity_decode( preg_replace( '/<[^>]+>/', ' ', preg_replace( '/<head\b.*?<\/head>/is', '', (string) $body ) ), ENT_QUOTES, 'UTF-8' ) ) );
		$text = trim( preg_replace( '/\s*The exception stack trace is:.*$/is', '', $text ) );
		return mb_substr( $text, 0, $max );
	}

	/**
	 * Build the legacy ProspectImport.aspx request URL.
	 *
	 * @param array $data Contact data in lowercase format
	 * @return string
	 */
	public function build_legacy_url( $data )
	{
		$endpoint = 'custom/ProspectImport.aspx';

		// Encode the data in the legacy format (Key:Value~Key:Value~...)
		$dataString = $this->encode_legacy_data($data);

		return untrailingslashit( $this->apiUrl ) . '/' . $endpoint . "?ProspectData=$dataString";
	}

	/**
	 * Maximum lengths documented by BuilderCMS (see docs/BuilderCMS import info.md).
	 * Email is intentionally absent: truncating an address would send to a different, wrong one.
	 */
	const MAX_LENGTHS = [
		'firstname' => 30,
		'lastname' => 50,
		'phone' => 20,
		'workphone' => 20,
		'cellphone' => 20,
		'streetaddress' => 500,
		'workstreetaddress' => 500,
		'city' => 50,
		'workcity' => 50,
		'comments' => 1000,
	];

	/**
	 * Make every field safe to send: scalar string, valid UTF-8, no control characters,
	 * no legacy delimiter, and within BuilderCMS's documented length. Idempotent.
	 *
	 * @param array $data Contact data (any key case)
	 * @param bool  $legacy True for the legacy tilde-delimited format: removes ~ from values
	 * @return array
	 */
	public function clean_data( $data, $legacy = false )
	{
		$clean = [];
		foreach ( (array) $data as $key => $value ) {
			// Field names are ours or an admin's, but keep them delimiter-safe as well
			$key = preg_replace('/[^A-Za-z0-9_]/', '', (string) $key);
			if ($key === '') {
				continue;
			}

			if ( is_array($value) ) {
				$value = implode(', ', array_filter($value, 'is_scalar'));
			} elseif ( ! is_scalar($value) ) {
				$value = '';
			}
			$value = (string) $value;

			$value = wp_check_invalid_utf8($value, true);
			$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
			if ($legacy) {
				$value = str_replace('~', '-', $value);
			}
			$value = trim($value);

			$max = self::MAX_LENGTHS[strtolower($key)] ?? 0;
			if ($max && mb_strlen($value, 'UTF-8') > $max) {
				$value = trim(mb_substr($value, 0, $max, 'UTF-8'));
			}

			$clean[$key] = $value;
		}
		return $clean;
	}

	/**
	 * Encode data in the legacy BuilderCMS format
	 * Format: Key:Value~Key:Value~Key:Value
	 * 
	 * @param array $data Data to encode
	 * @return string URL-encoded data string
	 */
	private function encode_legacy_data($data)
	{
		// Always clean first: BuilderCMS decodes the whole string before splitting on ~, so
		// encoding values can't protect the delimiters. They must be removed from the values.
		$data = $this->clean_data($data, true);

		// Same format as the Elementor integration
		$datastring = implode('~', array_map(function($key, $value) {
			return $key.':'.$value;
		}, array_keys($data), $data));
	
		return urlencode($datastring);
	}

}
