<?php
/**
 * Keeps the location of members-only PDFs out of public responses, and warns
 * when the web server serves the protected directory.
 *
 * @package NewspaperArchive
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether an attachment currently lives in protected storage.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function newspaper_archive_is_protected_attachment( $attachment_id ) {
	return (bool) get_post_meta( $attachment_id, '_newspaper_archive_original_file', true );
}

/**
 * Replace the direct URL of a protected PDF with the access-checked endpoint.
 *
 * @param string $url           Direct file URL.
 * @param int    $attachment_id Attachment ID.
 * @return string
 */
function newspaper_archive_filter_attachment_url( $url, $attachment_id ) {
	if ( ! newspaper_archive_is_protected_attachment( $attachment_id ) ) {
		return $url;
	}
	$issues = get_posts(
		array(
			'post_type'      => 'newspaper_issue',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_newspaper_archive_pdf_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => absint( $attachment_id ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	return $issues ? add_query_arg( 'newspaper_archive_pdf', $issues[0], home_url( '/' ) ) : home_url( '/' );
}
add_filter( 'wp_get_attachment_url', 'newspaper_archive_filter_attachment_url', 99, 2 );

/**
 * Strip file locations of protected PDFs from the media REST API.
 *
 * @param WP_REST_Response $response   Response.
 * @param WP_Post          $attachment Attachment.
 * @return WP_REST_Response
 */
function newspaper_archive_rest_prepare_attachment( $response, $attachment ) {
	if ( ! newspaper_archive_is_protected_attachment( $attachment->ID ) || current_user_can( 'edit_post', $attachment->ID ) ) {
		return $response;
	}
	$data = $response->get_data();
	// The GUID keeps the original public path.
	foreach ( array( 'guid', 'description' ) as $field ) {
		if ( isset( $data[ $field ] ) ) {
			$data[ $field ] = array( 'rendered' => '' );
		}
	}
	// Newer WordPress versions also publish the stored filename.
	foreach ( array( 'source_url', 'filename' ) as $field ) {
		if ( isset( $data[ $field ] ) ) {
			$data[ $field ] = '';
		}
	}
	if ( isset( $data['media_details'] ) ) {
		$data['media_details'] = new stdClass();
	}
	$response->set_data( $data );
	return $response;
}
add_filter( 'rest_prepare_attachment', 'newspaper_archive_rest_prepare_attachment', 99, 2 );

/**
 * Hide the attachment ID of members-only issues from people who cannot edit them.
 *
 * @param WP_REST_Response $response Response.
 * @param WP_Post          $post     Issue.
 * @return WP_REST_Response
 */
function newspaper_archive_rest_prepare_issue( $response, $post ) {
	if ( 'members' !== newspaper_archive_meta( $post->ID, 'access' ) || current_user_can( 'edit_post', $post->ID ) ) {
		return $response;
	}
	$data = $response->get_data();
	if ( isset( $data['meta']['_newspaper_archive_pdf_id'] ) ) {
		unset( $data['meta']['_newspaper_archive_pdf_id'] );
		$response->set_data( $data );
	}
	return $response;
}
add_filter( 'rest_prepare_newspaper_issue', 'newspaper_archive_rest_prepare_issue', 99, 2 );

/**
 * Request a test file from the protected directory the way a visitor would.
 *
 * @return string 'exposed', 'protected' or 'unknown'.
 */
function newspaper_archive_exposure_status() {
	$status = get_transient( 'newspaper_archive_exposure' );
	if ( false !== $status ) {
		return $status;
	}
	$status     = 'unknown';
	$directory  = newspaper_archive_private_dir();
	$filesystem = newspaper_archive_filesystem();
	if ( $directory && $filesystem ) {
		$token = wp_generate_password( 32, false );
		$name  = 'check-' . $token . '.txt';
		$path  = trailingslashit( $directory ) . $name;
		if ( $filesystem->put_contents( $path, $token, FS_CHMOD_FILE ) ) {
			$url      = trailingslashit( wp_upload_dir()['baseurl'] ) . 'newspaper-archive-private/' . $name;
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 5,
					'redirection' => 0,
				)
			);
			if ( ! is_wp_error( $response ) ) {
				// A redirect or server error proves nothing either way.
				if ( wp_remote_retrieve_body( $response ) === $token ) {
					$status = 'exposed';
				} elseif ( in_array( (int) wp_remote_retrieve_response_code( $response ), array( 401, 403, 404 ), true ) ) {
					$status = 'protected';
				}
			}
			$filesystem->delete( $path );
		}
	}
	set_transient( 'newspaper_archive_exposure', $status, 'exposed' === $status ? 5 * MINUTE_IN_SECONDS : 12 * HOUR_IN_SECONDS );
	return $status;
}

/**
 * Warn administrators when protected PDFs can be downloaded directly.
 */
function newspaper_archive_exposure_admin_notice() {
	$screen = get_current_screen();
	if ( ! current_user_can( 'manage_options' ) || ! $screen || 'newspaper_issue' !== $screen->post_type ) {
		return;
	}
	if ( ! is_dir( trailingslashit( wp_upload_dir()['basedir'] ) . 'newspaper-archive-private' ) || 'exposed' !== newspaper_archive_exposure_status() ) {
		return;
	}
	$path = trailingslashit( (string) wp_parse_url( wp_upload_dir()['baseurl'], PHP_URL_PATH ) ) . 'newspaper-archive-private/';
	printf(
		'<div class="notice notice-error"><p>%s</p><pre>%s</pre></div>',
		esc_html__( 'Newspaper Archive: your web server serves files from the protected folder, so members-only PDFs can be downloaded without logging in. On Nginx, add this rule to the server configuration and reload Nginx:', 'newspaper-archive' ),
		esc_html( "location ^~ {$path} {\n    deny all;\n}" )
	);
}
add_action( 'admin_notices', 'newspaper_archive_exposure_admin_notice' );
