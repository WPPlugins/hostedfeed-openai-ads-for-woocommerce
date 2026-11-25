<?php

defined( 'ABSPATH' ) || exit;

final class PF_OAI_Ads_Catalog {
	private $variant_selections = array();

	const COLUMNS = array(
		'item_id',
		'group_id',
		'listing_has_variations',
		'variant_dict',
		'offer_id',
		'title',
		'description',
		'url',
		'brand',
		'seller_name',
		'image_url',
		'availability',
		'price',
		'gtin',
		'mpn',
		'condition',
		'product_category',
		'color',
		'size',
		'material',
		'sale_price',
		'additional_image_urls',
		'seller_url',
		'store_country',
		'is_eligible_search',
		'is_eligible_checkout',
		'is_ads_eligible',
	);

	public static function exclusion_summary( array $excluded ) {
		$labels = array(
			/* translators: %d: number of products. */
			'variant_options'   => __( '%d without selected variation options', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'price'             => __( '%d without a price', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'image'             => __( '%d without a product image', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'brand_ambiguous'   => __( '%d with more than one brand', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'brand_missing'     => __( '%d without a brand', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'title'             => __( '%d without a name', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'url'               => __( '%d without a public product URL', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'variant_duplicate' => __( '%d repeating the options of another variation', 'hostedfeed-openai-ads-for-woocommerce' ),
			/* translators: %d: number of products. */
			'unreadable'        => __( '%d that WooCommerce could not read', 'hostedfeed-openai-ads-for-woocommerce' ),
		);

		$counts = array();
		foreach ( array_keys( $labels ) as $reason ) {
			if ( ! empty( $excluded[ $reason ] ) ) {
				$counts[ $reason ] = absint( $excluded[ $reason ] );
			}
		}
		if ( empty( $counts ) ) {
			return '';
		}
		arsort( $counts );

		$parts = array();
		foreach ( $counts as $reason => $count ) {
			$parts[] = sprintf( $labels[ $reason ], $count );
		}

		/* translators: %s: comma-separated list of exclusion reasons with product counts. */
		return sprintf( __( 'Excluded: %s.', 'hostedfeed-openai-ads-for-woocommerce' ), implode( ', ', $parts ) );
	}

	public function build_snapshot( array $selected_categories = array() ) {
		$store_brand = $this->plain_text( get_bloginfo( 'name' ) );
		$this->variant_selections = array();
		// Prices as a shopper sees them before giving an address: the store's base location.
		add_filter( 'woocommerce_get_tax_location', array( $this, 'base_tax_location' ), PHP_INT_MAX );
		try {
			return $this->collect_snapshot( $selected_categories, $store_brand );
		} catch ( Throwable $error ) {
			// The product list itself could not be read; the previous file stays published.
			return new WP_Error( 'catalog_unreadable', __( 'WooCommerce could not read the product catalog.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		} finally {
			remove_filter( 'woocommerce_get_tax_location', array( $this, 'base_tax_location' ), PHP_INT_MAX );
		}
	}

	public function base_tax_location() {
		return array(
			WC()->countries->get_base_country(),
			WC()->countries->get_base_state(),
			WC()->countries->get_base_postcode(),
			WC()->countries->get_base_city(),
		);
	}

	private function collect_snapshot( array $selected_categories, $store_brand ) {
		$rows         = array();
		$excluded     = array();
		$source_items = 0;
		$filtered     = 0;
		$page         = 1;

		do {
			$result = wc_get_products(
				array(
					'status'   => 'publish',
					'limit'    => 100,
					'page'     => $page,
					'paginate' => true,
					'orderby'  => 'ID',
					'order'    => 'ASC',
					'return'   => 'objects',
				)
			);

			foreach ( $result->products as $product ) {
				try {
					$this->collect_product( $product, $selected_categories, $store_brand, $rows, $excluded, $source_items, $filtered );
				} catch ( Throwable $error ) {
					++$source_items;
					$this->collect( new WP_Error( 'unreadable' ), $rows, $excluded );
				}
			}

			++$page;
		} while ( $page <= $result->max_num_pages );

		if ( 0 === $source_items ) {
			$message = empty( $selected_categories )
				? __( 'No published simple products or variations were found.', 'hostedfeed-openai-ads-for-woocommerce' )
				: __( 'No published simple products or variations were found in the selected product categories.', 'hostedfeed-openai-ads-for-woocommerce' );
			return new WP_Error( 'catalog_empty', $message );
		}

		if ( empty( $rows ) ) {
			return new WP_Error( 'catalog_data', trim( __( 'No eligible products could be added to the feed.', 'hostedfeed-openai-ads-for-woocommerce' ) . ' ' . self::exclusion_summary( $excluded ) ) );
		}

		return array(
			'csv'               => $this->render_csv( $this->with_offer_ids( $rows ) ),
			'business_csv'      => $this->business_csv( $this->with_offer_ids( $rows ) ),
			'source_items'      => $source_items,
			'output_items'      => count( $rows ),
			'excluded_items'    => max( 0, $source_items - count( $rows ) ),
			'excluded_reasons'  => $excluded,
			'filtered_products' => $filtered,
		);
	}

	private function collect_product( $product, array $selected_categories, $store_brand, array &$rows, array &$excluded, &$source_items, &$filtered ) {
		if ( ! $product instanceof WC_Product || 'hidden' === $product->get_catalog_visibility() ) {
			return;
		}
		if ( ! $product->is_type( 'variable' ) && ! $product->is_type( 'simple' ) ) {
			return;
		}
		if ( ! $this->matches_categories( $product, $selected_categories ) ) {
			++$filtered;
			return;
		}

		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation instanceof WC_Product_Variation || 'publish' !== get_post_status( $variation_id ) ) {
					continue;
				}
				++$source_items;
				$this->collect( $this->safe_row( $variation, $product, $store_brand ), $rows, $excluded );
			}
			return;
		}

		++$source_items;
		$this->collect( $this->safe_row( $product, null, $store_brand ), $rows, $excluded );
	}

	/**
	 * One product that a theme or another plugin breaks while it is read must not keep the
	 * whole catalog out of date: it is left out and counted, and the rest of the feed is built.
	 */
	private function safe_row( WC_Product $product, ?WC_Product $parent, $store_brand ) {
		try {
			return $this->product_row( $product, $parent, $store_brand );
		} catch ( Throwable $error ) {
			return new WP_Error( 'unreadable' );
		}
	}

	/**
	 * The store's own product code is the offer ID only when no other row shares it.
	 */
	private function with_offer_ids( array $rows ) {
		$counts = array_count_values( array_filter( wp_list_pluck( $rows, 'offer_id' ), 'strlen' ) );
		foreach ( $rows as $index => $row ) {
			if ( '' !== $row['offer_id'] && 1 !== $counts[ $row['offer_id'] ] ) {
				$rows[ $index ]['offer_id'] = '';
			}
		}
		return $rows;
	}

	private function collect( $row, array &$rows, array &$excluded ) {
		if ( is_wp_error( $row ) ) {
			$reason              = $row->get_error_code();
			$excluded[ $reason ] = isset( $excluded[ $reason ] ) ? $excluded[ $reason ] + 1 : 1;
			return;
		}

		$rows[] = $row;
	}

	private function matches_categories( WC_Product $product, array $selected_categories ) {
		if ( empty( $selected_categories ) ) {
			return true;
		}

		foreach ( $product->get_category_ids() as $category_id ) {
			if ( in_array( absint( $category_id ), $selected_categories, true ) ) {
				return true;
			}

			$ancestors = get_ancestors( absint( $category_id ), 'product_cat', 'taxonomy' );
			if ( array_intersect( $selected_categories, array_map( 'absint', $ancestors ) ) ) {
				return true;
			}
		}

		return false;
	}

	private function product_row( WC_Product $product, ?WC_Product $parent, $store_brand ) {
		$source   = $parent ? $parent : $product;
		$variants = $this->variant_data( $product, $parent );
		if ( null === $variants ) {
			return new WP_Error( 'variant_options' );
		}

		$regular_price = $this->display_price( $product, $this->regular_price( $product ) );
		$price         = $this->money( $regular_price );
		if ( '' === $price ) {
			return new WP_Error( 'price' );
		}

		$image_url = $this->image_url( $product, $parent );
		if ( '' === $image_url ) {
			return new WP_Error( 'image' );
		}

		$brand = $this->brand( $source, $store_brand );
		if ( is_wp_error( $brand ) ) {
			return $brand;
		}

		$title       = $this->title( $product, $parent );
		$description = $this->description( $product, $parent );
		if ( '' === $title || '' === $description ) {
			return new WP_Error( 'title' );
		}

		$url = $product->get_permalink();
		if ( ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'url' );
		}

		$attributes = $this->product_attributes( $source, $variants );

		// The promotional price only when the store shows it below the regular price.
		$sale_price = '';
		if ( $product->is_on_sale() ) {
			$sale_amount = $this->display_price( $product, $product->get_sale_price() );
			if ( is_numeric( $sale_amount ) && (float) $sale_amount < (float) $regular_price ) {
				$sale_price = $this->money( $sale_amount );
			}
		}

		if ( '' !== $variants['group_id'] ) {
			$options = json_decode( $variants['variant_dict'], true );
			ksort( $options );
			$selection = $variants['group_id'] . "\n" . wp_json_encode( $options );
			if ( isset( $this->variant_selections[ $selection ] ) ) {
				return new WP_Error( 'variant_duplicate' );
			}
			$this->variant_selections[ $selection ] = true;
		}

		return array(
			'item_id'               => $this->item_id( $product ),
			'group_id'              => $variants['group_id'],
			'listing_has_variations' => $variants['listing_has_variations'],
			'variant_dict'         => $variants['variant_dict'],
			'offer_id'             => $this->plain_text( $product->get_sku( 'edit' ) ),
			'title'                => $title,
			'description'          => $description,
			'url'                  => esc_url_raw( $url ),
			'brand'                => $brand,
			'seller_name'          => $this->plain_text( get_bloginfo( 'name' ) ),
			'image_url'            => esc_url_raw( $image_url ),
			'availability'         => $this->availability( $product ),
			'price'                => $price,
			'gtin'                 => $this->gtin( $product ),
			'mpn'                  => $product instanceof WC_Product_Variation ? '' : $this->attribute_value( $product, array( 'pa_mpn', 'mpn' ) ),
			'condition'            => $this->condition( $source ),
			'product_category'     => $this->category( $source ),
			'color'                => $attributes['color'],
			'size'                 => $attributes['size'],
			'material'             => $attributes['material'],
			'sale_price'           => $sale_price,
			'additional_image_urls' => $this->additional_images( $product ),
			'seller_url'           => esc_url_raw( home_url( '/' ) ),
			'is_eligible_search'   => 'true',
			'is_eligible_checkout' => 'false',
			'is_ads_eligible'      => 'true',
			'store_country'        => $this->store_country(),
		);
	}

	private function store_country() {
		$base_location = wc_get_base_location();
		$country       = isset( $base_location['country'] ) ? strtoupper( $base_location['country'] ) : '';
		return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
	}

	private function variant_data( WC_Product $product, ?WC_Product $parent = null ) {
		if ( ! $product instanceof WC_Product_Variation || ! $parent ) {
			return array(
				'group_id'              => '',
				'listing_has_variations' => '',
				'variant_dict'          => '',
				'color'                 => '',
				'size'                  => '',
				'material'              => '',
			);
		}

		$options = array();
		$attributes = array(
			'color'    => '',
			'size'     => '',
			'material' => '',
		);
		foreach ( $product->get_variation_attributes() as $name => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}

			$name  = preg_replace( '/^attribute_/', '', $name );
			$label = wc_attribute_label( $name, $parent );
			if ( taxonomy_exists( $name ) ) {
				$term = get_term_by( 'slug', $value, $name );
				if ( $term && ! is_wp_error( $term ) ) {
					$value = $term->name;
				}
			}

			$label = $this->plain_text( $label );
			$value = $this->plain_text( $value );
			if ( '' !== $label && '' !== $value ) {
				$options[ $label ] = $value;
				$key = $this->feed_attribute_name( $name );
				if ( ! $key ) {
					$key = $this->feed_attribute_name( $label );
				}
				if ( $key ) {
					$attributes[ $key ] = $value;
				}
			}
		}

		if ( empty( $options ) ) {
			return null;
		}

		return array_merge(
			$attributes,
			array(
				'group_id'              => 'wc_product_' . $parent->get_id(),
				'listing_has_variations' => 'true',
				'variant_dict'          => wp_json_encode( $options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			)
		);
	}

	private function product_attributes( WC_Product $product, array $variants ) {
		$attributes = array(
			'color'    => $this->attribute_value( $product, array( 'pa_color', 'color', 'colour', 'pa_colour', 'colour', 'pa_kolor', 'kolor' ) ),
			'size'     => $this->attribute_value( $product, array( 'pa_size', 'size', 'pa_rozmiar', 'rozmiar' ) ),
			'material' => $this->attribute_value( $product, array( 'pa_material', 'material', 'pa_materiał', 'materiał' ) ),
		);

		foreach ( $attributes as $name => $value ) {
			if ( ! empty( $variants[ $name ] ) ) {
				$attributes[ $name ] = $variants[ $name ];
			}
		}

		return $attributes;
	}

	private function feed_attribute_name( $name ) {
		$name = strtolower( sanitize_title( preg_replace( '/^(?:attribute_|pa_)/', '', (string) $name ) ) );
		$names = array(
			'color'    => array( 'color', 'colour', 'kolor' ),
			'size'     => array( 'size', 'rozmiar' ),
			'material' => array( 'material', 'materiał' ),
		);

		foreach ( $names as $field => $aliases ) {
			if ( in_array( $name, $aliases, true ) ) {
				return $field;
			}
		}

		return '';
	}

	private function item_id( WC_Product $product ) {
		return ( $product instanceof WC_Product_Variation ? 'wc_variation_' : 'wc_product_' ) . $product->get_id();
	}

	private function title( WC_Product $product, ?WC_Product $parent = null ) {
		$title = $parent ? $parent->get_name() : $product->get_name();
		if ( $product instanceof WC_Product_Variation ) {
			$attributes = wc_get_formatted_variation( $product, true, false, true );
			if ( $attributes ) {
				$title .= ' - ' . $attributes;
			}
		}

		return $this->truncate( $this->plain_text( $title ), 150 );
	}

	private function description( WC_Product $product, ?WC_Product $parent = null ) {
		$description = $product->get_description();
		if ( '' === trim( $description ) && $parent ) {
			$description = $parent->get_short_description();
			if ( '' === trim( $description ) ) {
				$description = $parent->get_description();
			}
		}
		if ( '' === trim( $description ) ) {
			$description = $product->get_short_description();
		}
		if ( '' === trim( $description ) ) {
			$description = $parent ? $parent->get_name() : $product->get_name();
		}

		return $this->truncate( str_replace( '"', "'", $this->plain_text( $description ) ), 1500 );
	}

	private function image_url( WC_Product $product, ?WC_Product $parent = null ) {
		$image_id = $product->get_image_id();
		if ( ! $image_id && $parent ) {
			$image_id = $parent->get_image_id();
		}
		return $image_id ? $this->attachment_url( $image_id ) : '';
	}

	/**
	 * A public image address, or nothing when the file is gone from the uploads directory.
	 * Images served from elsewhere (a CDN or offloaded media) are kept as WordPress reports them.
	 */
	private function attachment_url( $attachment_id ) {
		$url     = (string) wp_get_attachment_url( $attachment_id );
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['error'] ) && 0 === strpos( $url, trailingslashit( $uploads['baseurl'] ) ) ) {
			$file = get_attached_file( $attachment_id );
			return $file && file_exists( $file ) && wp_http_validate_url( $url ) ? $url : '';
		}

		// Elsewhere only the form is checked: resolving every CDN host would slow the feed and
		// drop hosts that resolve to private addresses for this server.
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] ) && in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) && empty( $parts['user'] ) ? $url : '';
	}

	private function brand( WC_Product $product, $store_brand ) {
		$brands = get_the_terms( $product->get_id(), 'product_brand' );
		if ( ! is_array( $brands ) || empty( $brands ) ) {
			$brands = $this->attribute_values( $product, array( 'pa_brand', 'brand', 'marka' ) );
		} else {
			$brands = wp_list_pluck( $brands, 'name' );
		}

		$brands = array_values( array_unique( array_filter( array_map( array( $this, 'plain_text' ), $brands ), 'strlen' ) ) );
		if ( 1 === count( $brands ) ) {
			return $brands[0];
		}
		if ( count( $brands ) > 1 ) {
			return new WP_Error( 'brand_ambiguous' );
		}

		return '' !== $store_brand ? $store_brand : new WP_Error( 'brand_missing' );
	}

	private function attribute_value( WC_Product $product, array $names ) {
		$values = $this->attribute_values( $product, $names );
		return 1 === count( $values ) ? $this->plain_text( (string) reset( $values ) ) : '';
	}

	private function attribute_values( WC_Product $product, array $names ) {
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			$name = strtolower( wc_clean( $attribute->get_name() ) );
			if ( in_array( $name, $names, true ) ) {
				$values = $attribute->is_taxonomy()
					? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) )
					: $attribute->get_options();
				if ( is_array( $values ) && ! empty( $values ) ) {
					return array_map( 'strval', $values );
				}
			}
		}

		return array();
	}

	private function condition( WC_Product $product ) {
		$value = strtolower( $this->attribute_value( $product, array( 'pa_condition', 'condition', 'stan' ) ) );
		return in_array( $value, array( 'new', 'refurbished', 'used' ), true ) ? $value : '';
	}

	private function category( WC_Product $product ) {
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return '';
		}

		usort(
			$terms,
			static function ( $left, $right ) {
				$depth = count( get_ancestors( $right->term_id, 'product_cat', 'taxonomy' ) ) - count( get_ancestors( $left->term_id, 'product_cat', 'taxonomy' ) );
				return 0 !== $depth ? $depth : $left->term_id - $right->term_id;
			}
		);
		$path   = array_reverse( get_ancestors( $terms[0]->term_id, 'product_cat', 'taxonomy' ) );
		$path[] = $terms[0]->term_id;
		$names  = array();
		foreach ( $path as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$names[] = $this->plain_text( $term->name );
			}
		}
		return implode( ' > ', $names );
	}

	private function additional_images( WC_Product $product ) {
		if ( $product instanceof WC_Product_Variation ) {
			return '';
		}
		$images = array();
		foreach ( $product->get_gallery_image_ids() as $image_id ) {
			$url = $this->attachment_url( $image_id );
			if ( '' !== $url && (int) $image_id !== (int) $product->get_image_id() ) {
				$images[] = str_replace( ',', '%2C', esc_url_raw( $url ) );
			}
		}
		return implode( ',', array_unique( $images ) );
	}

	private function regular_price( WC_Product $product ) {
		$price = $product->get_regular_price();
		return '' !== $price ? $price : $product->get_price();
	}

	/**
	 * The amount as the store shows it to shoppers: with or without tax, following the
	 * WooCommerce tax display setting for the shop.
	 */
	private function display_price( WC_Product $product, $amount ) {
		if ( '' === (string) $amount || ! is_numeric( $amount ) ) {
			return '';
		}

		return self::decimal( wc_get_price_to_display( $product, array( 'price' => $amount, 'qty' => 1 ) ) );
	}

	/**
	 * A number as text with a dot for decimals whatever the server locale: before PHP 8 a number
	 * cast to text follows the locale, and "123,45" would leave the product without a price.
	 */
	public static function decimal( $value ) {
		return rtrim( rtrim( sprintf( '%.10F', (float) $value ), '0' ), '.' );
	}

	private function money( $amount ) {
		if ( '' === (string) $amount || ! is_numeric( $amount ) || (float) $amount <= 0 ) {
			return '';
		}

		return wc_format_decimal( $amount, 2 ) . ' ' . get_woocommerce_currency();
	}

	private function availability( WC_Product $product ) {
		if ( $product->is_on_backorder( 1 ) ) {
			return 'backorder';
		}
		if ( $product->is_in_stock() ) {
			return 'in_stock';
		}

		return 'out_of_stock';
	}

	private function gtin( WC_Product $product ) {
		$value = method_exists( $product, 'get_global_unique_id' ) ? $product->get_global_unique_id() : $product->get_meta( '_global_unique_id', true );
		$value = preg_replace( '/[^0-9]/', '', (string) $value );
		return $this->valid_gtin( $value ) ? $value : '';
	}

	private function valid_gtin( $value ) {
		$length = strlen( $value );
		if ( ! in_array( $length, array( 8, 12, 13, 14 ), true ) ) {
			return false;
		}

		$sum    = 0;
		$weight = 3;
		for ( $index = $length - 2; $index >= 0; --$index ) {
			$sum   += (int) $value[ $index ] * $weight;
			$weight = 3 === $weight ? 1 : 3;
		}

		return ( 10 - ( $sum % 10 ) ) % 10 === (int) $value[ $length - 1 ];
	}

	private function plain_text( $value ) {
		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) ) );
	}

	private function truncate( $value, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}

	/**
	 * The country ChatGPT Business Hub shows the products in: the store's own country.
	 */
	public static function business_hub_country() {
		$base_location = wc_get_base_location();
		$country       = isset( $base_location['country'] ) ? strtoupper( $base_location['country'] ) : '';
		return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
	}

	/**
	 * The separate ChatGPT Business Hub export: the same rows with the target country on each,
	 * which the Ads feed leaves out because OpenAI Ads drops rows that carry it.
	 */
	private function business_csv( array $rows ) {
		$country = self::business_hub_country();
		if ( '' === $country ) {
			return '';
		}
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['target_countries'] = $country;
		}
		return $this->render_csv( $rows, array_merge( self::COLUMNS, array( 'target_countries' ) ) );
	}

	private function render_csv( array $rows, array $columns = self::COLUMNS ) {
		$csv = $this->csv_line( $columns );
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $columns as $column ) {
				$values[] = isset( $row[ $column ] ) ? $row[ $column ] : '';
			}
			$csv .= $this->csv_line( $values );
		}

		return $csv;
	}

	private function csv_line( array $values ) {
		$escaped = array_map(
			static function ( $value ) {
				$value = (string) $value;
				if ( preg_match( '/[",\r\n]/', $value ) ) {
					return '"' . str_replace( '"', '""', $value ) . '"';
				}
				return $value;
			},
			$values
		);
		return implode( ',', $escaped ) . "\r\n";
	}
}
