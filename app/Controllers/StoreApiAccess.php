<?php
/**
 * WooCommerce Store API access policy for password-protected parents.
 *
 * @package Rtwpvg\Controllers
 */

namespace Rtwpvg\Controllers;

defined( 'ABSPATH' ) || exit;

/**
 * Withholds a published variation from the WooCommerce Store API products routes
 * when its actual parent product is password protected and the visitor has not
 * satisfied the password (or cannot edit the parent).
 *
 * This enforces a stricter privacy policy than WooCommerce's documented Store API
 * behaviour, which treats a variation as independently viewable because the
 * variation post itself carries no password. The policy is applied through the
 * core `rest_request_after_callbacks` filter, so no WooCommerce or WordPress core
 * files are modified and both the single-resource and collection routes are
 * covered before any response is returned to the client.
 */
class StoreApiAccess {

	/**
	 * Register the Store API response filter.
	 */
	public function __construct() {
		add_filter( 'rest_request_after_callbacks', [ $this, 'enforce_parent_password' ], 10, 3 );
	}

	/**
	 * Filter Store API product responses to honour the parent product password.
	 *
	 * @param \WP_REST_Response|\WP_Error|mixed $response Result from the route callback.
	 * @param array                             $handler  Route handler (unused).
	 * @param \WP_REST_Request                  $request  Current request.
	 *
	 * @return \WP_REST_Response|\WP_Error|mixed
	 */
	public function enforce_parent_password( $response, $handler, $request ) {
		unset( $handler );

		if ( ! $request instanceof \WP_REST_Request || 'GET' !== $request->get_method() ) {
			return $response;
		}

		if ( is_wp_error( $response ) || ! $response instanceof \WP_REST_Response ) {
			return $response;
		}

		if ( ! preg_match( '#^/wc/store/v\d+/products(?:/(?P<id>\d+))?/?$#', $request->get_route(), $matches ) ) {
			return $response;
		}

		// Single resource: reject when the variation is password-blocked.
		if ( isset( $matches['id'] ) && '' !== $matches['id'] ) {
			if ( $this->is_password_blocked( (int) $matches['id'] ) ) {
				return new \WP_Error(
					'woocommerce_rest_product_invalid_id',
					__( 'Invalid product ID.', 'woo-product-variation-gallery' ),
					[ 'status' => 404 ]
				);
			}

			return $response;
		}

		// Collection: drop any password-blocked variation before it is returned.
		$data = $response->get_data();

		if ( ! is_array( $data ) ) {
			return $response;
		}

		$filtered = array_values(
			array_filter(
				$data,
				function ( $item ) {
					$id = is_array( $item ) && isset( $item['id'] ) ? (int) $item['id'] : 0;

					return ! $this->is_password_blocked( $id );
				}
			)
		);

		if ( count( $filtered ) !== count( $data ) ) {
			$response->set_data( $filtered );
		}

		return $response;
	}

	/**
	 * Whether a product ID is a variation withheld by its parent's password.
	 *
	 * Only variations are considered; the actual parent is read from the variation
	 * itself (never from request input). `post_password_required()` returns false
	 * once the correct password cookie is present, and editors keep access via the
	 * `edit_post` capability — matching WordPress's native password semantics.
	 *
	 * @param int $product_id Product or variation ID from the route/response.
	 *
	 * @return bool
	 */
	protected function is_password_blocked( $product_id ) {
		if ( $product_id <= 0 ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_type( 'variation' ) ) {
			return false;
		}

		$parent_id = absint( $product->get_parent_id() );

		if ( ! $parent_id ) {
			return false;
		}

		$parent = get_post( $parent_id );

		if ( ! $parent || '' === (string) $parent->post_password ) {
			return false;
		}

		return post_password_required( $parent ) && ! current_user_can( 'edit_post', $parent_id );
	}
}
