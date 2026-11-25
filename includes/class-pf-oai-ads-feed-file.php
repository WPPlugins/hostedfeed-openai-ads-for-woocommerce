<?php

defined( 'ABSPATH' ) || exit;

final class PF_OAI_Ads_Feed_File {
	const TOKEN_OPTION = 'pf_oai_ads_feed_token';
	const DIRECTORY    = 'hostedfeed-openai-ads-for-woocommerce';
	const FILENAME     = 'products.csv';
	// The ChatGPT Business Hub export, next to the Ads feed under the same private address.
	const BUSINESS_FILENAME = 'business.csv';

	public function publish( $contents, $business = '' ) {
		$token = $this->get_token();
		if ( '' === $token ) {
			$token = $this->new_token();
		}

		$result = $this->write( $token, $contents, $business );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		update_option( self::TOKEN_OPTION, $token, false );
		return $result;
	}

	public function rotate( $contents, $business = '' ) {
		$old_token = $this->get_token();
		$new_token = $this->new_token();
		$result    = $this->write( $new_token, $contents, $business );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		update_option( self::TOKEN_OPTION, $new_token, false );
		if ( '' !== $old_token ) {
			$this->delete_token_files( $old_token );
		}

		return $result;
	}

	public function get_url( $filename = self::FILENAME ) {
		$token = $this->get_token();
		if ( '' === $token || ! file_exists( $this->path( $token, $filename ) ) ) {
			return '';
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return '';
		}

		return trailingslashit( $uploads['baseurl'] ) . self::DIRECTORY . '/' . rawurlencode( $token ) . '/' . $filename;
	}

	public function exists() {
		$token = $this->get_token();
		return '' !== $token && file_exists( $this->path( $token ) );
	}

	private function write( $token, $contents, $business = '' ) {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'upload_directory', sanitize_text_field( $uploads['error'] ) );
		}

		$directory = $this->directory( $token );
		if ( ! wp_mkdir_p( $directory ) ) {
			return new WP_Error( 'feed_directory', __( 'The feed directory could not be created.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}

		$temporary = tempnam( $directory, 'feed-' );
		if ( false === $temporary ) {
			return new WP_Error( 'feed_file', __( 'The temporary feed file could not be created.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}

		$filesystem = $this->filesystem();
		$written    = $filesystem->put_contents( $temporary, (string) $contents, 0644 );
		if ( ! $written || ! $filesystem->move( $temporary, $this->path( $token ), true ) ) {
			$filesystem->delete( $temporary, false, 'f' );
			return new WP_Error( 'feed_file', __( 'The product feed could not be written.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}

		// Business Hub keeps its last good file if this one cannot be written.
		$business_path = $this->path( $token, self::BUSINESS_FILENAME );
		if ( '' === (string) $business ) {
			if ( file_exists( $business_path ) ) {
				wp_delete_file( $business_path );
			}
		} else {
			$temporary = tempnam( $directory, 'feed-' );
			if ( false !== $temporary ) {
				if ( ! $filesystem->put_contents( $temporary, (string) $business, 0644 ) || ! $filesystem->move( $temporary, $business_path, true ) ) {
					$filesystem->delete( $temporary, false, 'f' );
				}
			}
		}

		$this->write_index( dirname( $directory ) );
		$this->write_index( $directory );

		return array(
			'path' => $this->path( $token ),
			'url'  => trailingslashit( $uploads['baseurl'] ) . self::DIRECTORY . '/' . rawurlencode( $token ) . '/' . self::FILENAME,
		);
	}

	private function write_index( $directory ) {
		$path = trailingslashit( $directory ) . 'index.html';
		if ( ! file_exists( $path ) ) {
			$this->filesystem()->put_contents( $path, '', 0644 );
		}
	}

	private function delete_token_files( $token ) {
		$directory = $this->directory( $token );
		foreach ( array( self::FILENAME, self::BUSINESS_FILENAME, 'index.html' ) as $filename ) {
			$path = trailingslashit( $directory ) . $filename;
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
		if ( is_dir( $directory ) ) {
			$this->filesystem()->delete( $directory, false, 'd' );
		}
	}

	private function filesystem() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		return new WP_Filesystem_Direct( null );
	}

	private function get_token() {
		$token = sanitize_key( get_option( self::TOKEN_OPTION, '' ) );
		return preg_match( '/^[a-z0-9]{40}$/', $token ) ? $token : '';
	}

	private function new_token() {
		return strtolower( wp_generate_password( 40, false, false ) );
	}

	private function directory( $token ) {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . self::DIRECTORY . '/' . $token;
	}

	private function path( $token, $filename = self::FILENAME ) {
		return trailingslashit( $this->directory( $token ) ) . $filename;
	}
}
