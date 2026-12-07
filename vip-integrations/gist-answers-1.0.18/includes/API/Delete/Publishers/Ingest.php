<?php
/**
 * Endpoint class for asking Gist.ai to remove a post URL that is no longer published.
 *
 * @package GistAnswers
 */

namespace GistAnswers\API\Delete\Publishers;

use GistAnswers\API\Endpoint;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Endpoint class for asking Gist.ai to remove a post URL that is no longer published.
 */
final class Ingest extends Endpoint {

	/**
	 * Required parameters for the endpoint request.
	 *
	 * @var array<mixed>
	 */
	protected array $required_params = array(
		'id',
		'url',
	);

	/**
	 * Optional parameters for the endpoint request.
	 *
	 * @var array<mixed>
	 */
	protected array $optional_params = array();

	/**
	 * Class constructor.
	 *
	 * @param string $publisher_id The publisher ID for the request.
	 * @param string $url          The URL of the post to be removed.
	 *
	 * @return void
	 */
	public function __construct( string $publisher_id, string $url ) {

		parent::__construct(
			'DELETE',
			'publishers/{id}/ingest',
			array(
				'id'  => $publisher_id,
				'url' => $url,
			)
		);

		do_action( 'gist_answers_delete_publishers_ingest', $publisher_id, $url, $this->response() );
	}
}
