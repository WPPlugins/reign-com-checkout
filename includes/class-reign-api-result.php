<?php
/**
 * What one gateway call came to, for the caller to branch on.
 *
 * ok is true only for a 2xx answer whose body is a JSON object. Otherwise code says why: the
 * Problem's own code, reign_http_ and the status for an answer without one, or a reign_ code of
 * the client's own for a call that got no answer or sent no request. retryable says whether the
 * same call may go again under the same Idempotency-Key.
 *
 * A field given with the wrong type keeps its default, so every property always has the type its
 * docblock names.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Api_Result {

	/** Each field and its type, as gettype() names it. */
	const TYPES = array(
		'ok'         => 'boolean',
		'status'     => 'integer',
		'code'       => 'string',
		'detail'     => 'string',
		'data'       => 'array',
		'request_id' => 'string',
		'retryable'  => 'boolean',
	);

	/**
	 * Whether the gateway answered 2xx with a JSON object.
	 *
	 * @var bool
	 */
	public $ok = false;

	/**
	 * The HTTP status of the answer; 0 when no answer came.
	 *
	 * @var int
	 */
	public $status = 0;

	/**
	 * Why the call did not succeed; empty when ok.
	 *
	 * @var string
	 */
	public $code = '';

	/**
	 * The Problem's detail, or the client's own code when the client set one.
	 *
	 * @var string
	 */
	public $detail = '';

	/**
	 * The decoded body, a Problem included; empty when there is none.
	 *
	 * @var array
	 */
	public $data = array();

	/**
	 * The gateway's id of the request; empty when the answer names none.
	 *
	 * @var string
	 */
	public $request_id = '';

	/**
	 * Whether the same call may go again under the same Idempotency-Key.
	 *
	 * @var bool
	 */
	public $retryable = false;

	/**
	 * A result from the fields given; the rest keep their defaults.
	 *
	 * @param array $fields Properties by name. Unknown names and wrong-typed values are ignored.
	 */
	public function __construct( array $fields ) {
		foreach ( self::TYPES as $name => $type ) {
			if ( array_key_exists( $name, $fields ) && gettype( $fields[ $name ] ) === $type ) {
				$this->$name = $fields[ $name ];
			}
		}
	}
}
