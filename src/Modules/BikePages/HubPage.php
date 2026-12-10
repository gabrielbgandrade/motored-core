<?php
/**
 * Content of the motorcycle hubs (`/cubiertas-para/` and `/cubiertas-para/marca/{brand}/`, contract 1.34): the header
 * with breadcrumb, H1 and a one-sentence answer, the brand's model directory with factory sizes, its most used sizes,
 * a short FAQ and the matching JSON-LD nodes. One posts query + one profiles lookup per brand and request.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\BikePages;

use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Modules\Compatibility\TireSpecs;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and renders hub data (no hooks of its own: HubLinks calls it).
 */
final class HubPage {

	/**
	 * Per-request memo of brand data by term ID.
	 *
	 * @var array<int,array{models:list<array{name:string,url:string,front:list<string>,rear:list<string>}>,sizes:list<array{size:string,models:int,url:string}>}>
	 */
	private static array $brand_memo = array();

	/**
	 * Models (bike pages) of one brand with their factory sizes, and the brand's most used factory sizes.
	 *
	 * @param \WP_Term $term Brand term.
	 * @return array{models:list<array{name:string,url:string,front:list<string>,rear:list<string>}>,sizes:list<array{size:string,models:int,url:string}>}
	 */
	public static function brand_data( \WP_Term $term ): array {
		$tid = (int) $term->term_id;
		if ( isset( self::$brand_memo[ $tid ] ) ) {
			return self::$brand_memo[ $tid ];
		}
		$data = array(
			'models' => array(),
			'sizes'  => array(),
		);
		if ( ! function_exists( 'get_posts' ) ) {
			self::$brand_memo[ $tid ] = $data;
			return $data;
		}
		$posts = get_posts(
			array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Whole brand directory, one memoized query.
				'no_found_rows'  => true,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One bounded brand query per request.
					array(
						'taxonomy' => PostType::BRAND_TAXONOMY,
						'field'    => 'term_id',
						'terms'    => $tid,
					),
				),
			)
		);
		$slugs = array();
		foreach ( $posts as $p ) {
			$slugs[ $p->ID ] = (string) get_post_meta( $p->ID, BikePageSync::META_PRIMARY_SLUG, true );
		}
		$profiles = MatchEngine::bike_profile_many( array_values( array_filter( $slugs ) ) );
		$counts   = array();
		foreach ( $posts as $p ) {
			$prof = $profiles[ $slugs[ $p->ID ] ] ?? null;
			$axes = array(
				TireSpecs::POS_FRONT => array(),
				TireSpecs::POS_REAR  => array(),
			);
			foreach ( array_keys( $axes ) as $ax ) {
				foreach ( is_array( $prof ) && is_array( $prof[ $ax ] ?? null ) ? $prof[ $ax ] : array() as $canon => $entry ) {
					if ( is_array( $entry ) && TireSpecs::FIT_OEM === ( $entry['type'] ?? '' ) ) {
						$size          = (string) ( $entry['desig'] ?? $canon );
						$axes[ $ax ][] = $size;
						// A size counts once per model even when it fits both axes.
						$counts[ $size ][ $p->ID ] = true;
					}
				}
			}
			$link             = get_permalink( $p->ID );
			$data['models'][] = array(
				'name'  => self::model_name( (string) get_the_title( $p->ID ) ),
				'url'   => is_string( $link ) ? $link : '',
				'front' => array_values( array_unique( $axes[ TireSpecs::POS_FRONT ] ) ),
				'rear'  => array_values( array_unique( $axes[ TireSpecs::POS_REAR ] ) ),
			);
		}
		$sizes = array();
		foreach ( $counts as $size => $models ) {
			$sizes[] = array(
				'size'   => (string) $size,
				'models' => count( $models ),
				'url'    => (string) apply_filters( 'motored_compat_size_page_url', '', (string) $size ),
			);
		}
		usort(
			$sizes,
			static fn( array $a, array $b ): int => 0 !== ( $b['models'] <=> $a['models'] ) ? $b['models'] <=> $a['models'] : strnatcmp( $a['size'], $b['size'] )
		);
		$data['sizes']            = array_slice( $sizes, 0, 12 );
		self::$brand_memo[ $tid ] = $data;
		return $data;
	}

	/**
	 * Bike page title without its "Cubiertas para" lead ("Benelli TRK 251 (2019+)").
	 *
	 * @param string $title Post title.
	 */
	public static function model_name( string $title ): string {
		$name = trim( (string) preg_replace( '/^(?:cubiertas|neum[aá]ticos|tires)\s+(?:para|for)\s+/iu', '', $title ) );
		return '' !== $name ? $name : trim( $title );
	}

	/**
	 * Breadcrumb trail of a hub (Home > Tires by motorcycle [> Brand]).
	 *
	 * @param \WP_Term|null $term Brand term, or null for the archive.
	 * @return list<array{name:string,url:string}>
	 */
	public static function breadcrumbs( ?\WP_Term $term ): array {
		$archive = function_exists( 'get_post_type_archive_link' ) ? (string) get_post_type_archive_link( PostType::POST_TYPE ) : home_url( '/' . Config::base_slug() . '/' );
		$crumbs  = array(
			array(
				'name' => __( 'Home', 'motored-core' ),
				'url'  => home_url( '/' ),
			),
			array(
				'name' => __( 'Tires by motorcycle', 'motored-core' ),
				'url'  => $archive,
			),
		);
		if ( null !== $term ) {
			$link     = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
			$crumbs[] = array(
				'name' => $term->name,
				'url'  => is_string( $link ) ? $link : '',
			);
		}
		return $crumbs;
	}

	/**
	 * One-sentence answer under the hub H1 (plain text).
	 *
	 * @param \WP_Term|null $term Brand term, or null for the archive.
	 */
	public static function lead( ?\WP_Term $term ): string {
		if ( null === $term ) {
			return __( 'Choose your motorcycle brand and model to see its factory tire sizes, the approved alternatives and the compatible tires in stock.', 'motored-core' );
		}
		$count = count( self::brand_data( $term )['models'] );
		if ( 0 === $count ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number of motorcycle models, 2: motorcycle brand. */
			_n( 'Factory tire sizes for %1$s %2$s model: pick it to see the compatible tires in stock and the approved alternatives.', 'Factory tire sizes for %1$s %2$s models: pick yours to see the compatible tires in stock and the approved alternatives.', $count, 'motored-core' ),
			number_format_i18n( $count ),
			$term->name
		);
	}

	/**
	 * Meta description of a brand hub, naming its first models.
	 *
	 * @param \WP_Term $term Brand term.
	 */
	public static function brand_description( \WP_Term $term ): string {
		$models = self::brand_data( $term )['models'];
		if ( empty( $models ) ) {
			/* translators: %s: motorcycle brand name. */
			return sprintf( __( 'Check factory tire sizes and available stock for %s motorcycles.', 'motored-core' ), $term->name );
		}
		$names = array();
		foreach ( array_slice( $models, 0, 3 ) as $m ) {
			// "302S" from "Benelli 302S (2021+)": the brand and the years would push the description past 160 chars.
			$names[] = trim( (string) preg_replace( array( '/^' . preg_quote( $term->name, '/' ) . '\s+/iu', '/\s*\([^)]*\)\s*$/u' ), '', $m['name'] ) );
		}
		return sprintf(
			/* translators: 1: number of models, 2: motorcycle brand, 3: first model names. */
			_n( 'Factory tire sizes for %1$s %2$s model (%3$s): find yours and buy compatible tires with shipping across the country.', 'Factory tire sizes for %1$s %2$s models (%3$s…): find yours and buy compatible tires with shipping across the country.', count( $models ), 'motored-core' ),
			number_format_i18n( count( $models ) ),
			$term->name,
			implode( ', ', $names )
		);
	}

	/**
	 * Short FAQ of a brand hub (visible and FAQPage JSON-LD).
	 *
	 * @param \WP_Term $term Brand term.
	 * @return list<array{q:string,a:string}>
	 */
	public static function brand_faq( \WP_Term $term ): array {
		$data = self::brand_data( $term );
		if ( empty( $data['models'] ) || ! Config::faq_enabled() ) {
			return array();
		}
		$faq   = array();
		$sizes = array_map( static fn( array $s ): string => $s['size'], array_slice( $data['sizes'], 0, 4 ) );
		if ( ! empty( $sizes ) ) {
			$faq[] = array(
				/* translators: %s: motorcycle brand name. */
				'q' => sprintf( __( 'What tire sizes do %s motorcycles use?', 'motored-core' ), $term->name ),
				'a' => sprintf(
					/* translators: 1: motorcycle brand name, 2: comma-separated tire sizes. */
					__( 'It depends on the model. The most common factory sizes on %1$s motorcycles are %2$s. Pick your model on this page to see its exact front and rear sizes.', 'motored-core' ),
					$term->name,
					implode( ', ', $sizes )
				),
			);
		}
		$faq[] = array(
			/* translators: %s: motorcycle brand name. */
			'q' => sprintf( __( 'How do I know which tire fits my %s?', 'motored-core' ), $term->name ),
			'a' => __( 'Find your model and year on this page, or read the size printed on the sidewall of your current tire (for example 110/70R17). You can also save your motorcycle in My Garage to see which tires fit it across the store.', 'motored-core' ),
		);
		return $faq;
	}

	/**
	 * Header of a hub: breadcrumb, H1 (with kicker on brand hubs) and the one-sentence answer. Same BEM as the
	 * motorcycle page head (`.motored-bike-head`), so a theme styles both at once.
	 *
	 * @param \WP_Term|null $term Brand term, or null for the archive.
	 */
	public static function head_html( ?\WP_Term $term ): string {
		$crumbs = self::breadcrumbs( $term );
		$last   = count( $crumbs ) - 1;
		$lead   = self::lead( $term );
		$out    = '<header class="motored-bike-head motored-bike-head--hub"><nav class="motored-bike-crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'motored-core' ) . '"><ol class="motored-bike-crumbs__list">';
		foreach ( $crumbs as $i => $crumb ) {
			$out .= '<li class="motored-bike-crumbs__item">' . ( $i === $last
				? '<span aria-current="page">' . esc_html( $crumb['name'] ) . '</span>'
				: '<a href="' . esc_url( $crumb['url'] ) . '">' . esc_html( $crumb['name'] ) . '</a>' ) . '</li>';
		}
		$out .= '</ol></nav><h1 class="motored-bike-head__title">';
		$out .= null === $term
			? esc_html__( 'Tires by motorcycle', 'motored-core' )
			: '<span class="motored-bike-head__kicker">' . esc_html__( 'Tires for motorcycles', 'motored-core' ) . '</span> ' . esc_html( $term->name );
		$out .= '</h1>';
		if ( '' !== $lead ) {
			$out .= '<p class="motored-bike-head__answer">' . esc_html( $lead ) . '</p>';
		}
		return $out . '</header>';
	}

	/**
	 * Model cards of a brand hub: name and factory sizes per axis, each card links to the motorcycle page.
	 *
	 * @param \WP_Term $term Brand term.
	 */
	public static function models_html( \WP_Term $term ): string {
		$models = self::brand_data( $term )['models'];
		if ( empty( $models ) ) {
			return '';
		}
		$out = '<div class="motored-bike-hub motored-bike-hub--brand"><h2 class="motored-bike-hub__title">'
			/* translators: %s: motorcycle brand name. */
			. esc_html( sprintf( __( 'Choose your %s', 'motored-core' ), $term->name ) )
			. '</h2><ul class="motored-bike-hub__models motored-bike-hub__models--cards">';
		foreach ( $models as $m ) {
			$out .= '<li class="motored-bike-hub__model"><a class="motored-bike-hub__link" href="' . esc_url( '' !== $m['url'] ? $m['url'] : '#' ) . '">'
				. '<span class="motored-bike-hub__name">' . esc_html( $m['name'] ) . '</span>';
			$rows = array(
				TireSpecs::POS_FRONT => $m['front'],
				TireSpecs::POS_REAR  => $m['rear'],
			);
			if ( ! empty( $m['front'] ) || ! empty( $m['rear'] ) ) {
				$out .= '<span class="motored-bike-hub__sizes">';
				foreach ( $rows as $axis => $sizes ) {
					if ( empty( $sizes ) ) {
						continue;
					}
					$out .= '<span class="motored-bike-hub__size"><span class="motored-bike-hub__axis">' . esc_html( TireSpecs::position_label( $axis ) ) . '</span> '
						. esc_html( implode( ' / ', $sizes ) ) . '</span>';
				}
				$out .= '</span>';
			}
			$out .= '</a></li>';
		}
		return $out . '</ul></div>';
	}

	/**
	 * "Most common tire sizes on {brand} motorcycles": size tags (linked to their size page when it exists).
	 *
	 * @param \WP_Term $term Brand term.
	 */
	public static function sizes_html( \WP_Term $term ): string {
		$sizes = self::brand_data( $term )['sizes'];
		if ( empty( $sizes ) ) {
			return '';
		}
		$out = '<section class="motored-bike-hub__common"><h2 class="motored-bike-hub__title">'
			/* translators: %s: motorcycle brand name. */
			. esc_html( sprintf( __( 'Most common tire sizes on %s motorcycles', 'motored-core' ), $term->name ) )
			. '</h2><ul class="motored-bike-hub__tags">';
		foreach ( $sizes as $s ) {
			/* translators: %s: number of motorcycle models. */
			$meta  = sprintf( _n( '%s model', '%s models', $s['models'], 'motored-core' ), number_format_i18n( $s['models'] ) );
			$inner = '<strong class="motored-bike-hub__tag-size">' . esc_html( $s['size'] ) . '</strong> <span class="motored-bike-hub__tag-meta">' . esc_html( $meta ) . '</span>';
			$out  .= '<li class="motored-bike-hub__tag">' . ( '' !== $s['url'] ? '<a href="' . esc_url( $s['url'] ) . '">' . $inner . '</a>' : $inner ) . '</li>';
		}
		return $out . '</ul></section>';
	}

	/**
	 * Visible FAQ (same markup as the motorcycle page FAQ, `.motored-bike-faq`).
	 *
	 * @param list<array{q:string,a:string}> $faq Entries.
	 */
	public static function faq_html( array $faq ): string {
		if ( empty( $faq ) ) {
			return '';
		}
		$out = '<section class="motored-bike-faq"><h2>' . esc_html__( 'Frequently asked questions', 'motored-core' ) . '</h2>';
		foreach ( $faq as $item ) {
			$out .= '<details class="motored-bike-faq__item"><summary>' . esc_html( $item['q'] ) . '</summary><p>' . esc_html( $item['a'] ) . '</p></details>';
		}
		return $out . '</section>';
	}

	/**
	 * JSON-LD ItemList of links (models of a brand, brands of the archive).
	 *
	 * @param string                              $page_url Page URL (node @id base).
	 * @param list<array{name:string,url:string}> $items    Entries.
	 * @return array<string,mixed>|null
	 */
	public static function item_list_node( string $page_url, array $items ): ?array {
		$elements = array();
		foreach ( $items as $item ) {
			if ( '' === $item['url'] ) {
				continue;
			}
			$elements[] = array(
				'@type'    => 'ListItem',
				'position' => count( $elements ) + 1,
				'name'     => $item['name'],
				'url'      => $item['url'],
			);
		}
		if ( empty( $elements ) ) {
			return null;
		}
		return array(
			'@type'           => 'ItemList',
			'@id'             => $page_url . '#itemlist',
			'numberOfItems'   => count( $elements ),
			'itemListElement' => $elements,
		);
	}

	/**
	 * JSON-LD FAQPage of visible FAQ entries.
	 *
	 * @param string                         $page_url Page URL.
	 * @param list<array{q:string,a:string}> $faq      Entries.
	 * @return array<string,mixed>|null
	 */
	public static function faq_node( string $page_url, array $faq ): ?array {
		if ( empty( $faq ) ) {
			return null;
		}
		$questions = array();
		foreach ( $faq as $item ) {
			$questions[] = array(
				'@type'          => 'Question',
				'name'           => $item['q'],
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $item['a'],
				),
			);
		}
		return array(
			'@type'      => 'FAQPage',
			'@id'        => $page_url . '#faq',
			'mainEntity' => $questions,
		);
	}

	/**
	 * Resets the per-request memo (unit tests).
	 */
	public static function reset(): void {
		self::$brand_memo = array();
	}
}
