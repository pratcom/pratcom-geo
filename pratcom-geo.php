<?php
/**
 * Plugin Name: Pratcom GEO
 * Plugin URI:  https://github.com/pratcom/pratcom-geo
 * Description: Genere automatiquement /llms.txt (et /xx/llms.txt sur les sites multilingues) au format llmstxt.org, a partir du contenu publie. Titre = nom du site, resume = description Yoast ou slogan, sections deduites de la structure (pages, blog, pages legales). Reglages optionnels dans Reglages > Pratcom GEO. Compatible WPML et Yoast SEO. Mises a jour depuis les releases GitHub publiques. Aucun tiret cadratin dans la sortie.
 * Version:     1.1.0
 * Author:      Pratcom Media
 * Author URI:  https://pratcom.net/
 * License:     GPL-2.0-or-later
 * Text Domain: pratcom-geo
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Update URI:        https://github.com/pratcom/pratcom-geo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! defined( 'PRATCOM_GEO_VERSION' ) ) {
	define( 'PRATCOM_GEO_VERSION', '1.1.0' );
}

/* =========================================================================
 * 1. Langues (WPML)
 * ====================================================================== */

function pratcom_geo_default_lang() {
	$d = apply_filters( 'wpml_default_language', null );
	return $d ? $d : 'fr';
}

function pratcom_geo_langs() {
	$default = pratcom_geo_default_lang();
	$langs   = array( $default );
	$active  = apply_filters( 'wpml_active_languages', null );
	if ( is_array( $active ) ) {
		foreach ( array_keys( $active ) as $code ) {
			if ( ! in_array( $code, $langs, true ) ) {
				$langs[] = $code;
			}
		}
	}
	return $langs;
}

function pratcom_geo_other_langs( $lang ) {
	$out = array();
	foreach ( pratcom_geo_langs() as $code ) {
		if ( $code !== $lang ) {
			$out[] = $code;
		}
	}
	return $out;
}

function pratcom_geo_lang_name( $code ) {
	$active = apply_filters( 'wpml_active_languages', null );
	if ( is_array( $active ) && ! empty( $active[ $code ]['native_name'] ) ) {
		return $active[ $code ]['native_name'];
	}
	return strtoupper( $code );
}

/* =========================================================================
 * 2. Routage : rewrite rule + template_redirect
 * ====================================================================== */

function pratcom_geo_add_rewrite() {
	add_rewrite_rule( '^llms\.txt$', 'index.php?pratcom_geo=1', 'top' );
	$default = pratcom_geo_default_lang();
	foreach ( pratcom_geo_langs() as $code ) {
		if ( $code === $default ) {
			continue;
		}
		add_rewrite_rule(
			'^' . preg_quote( $code, '/' ) . '/llms\.txt$',
			'index.php?pratcom_geo=' . $code,
			'top'
		);
	}
}
add_action( 'init', 'pratcom_geo_add_rewrite' );

function pratcom_geo_query_vars( $vars ) {
	$vars[] = 'pratcom_geo';
	return $vars;
}
add_filter( 'query_vars', 'pratcom_geo_query_vars' );

function pratcom_geo_maybe_flush() {
	if ( get_option( 'pratcom_geo_rw_version' ) !== PRATCOM_GEO_VERSION ) {
		pratcom_geo_add_rewrite();
		flush_rewrite_rules( false );
		pratcom_geo_clear_cache(); // purge le cache transient a chaque changement de version.
		update_option( 'pratcom_geo_rw_version', PRATCOM_GEO_VERSION );
	}
}
add_action( 'init', 'pratcom_geo_maybe_flush', 99 );

function pratcom_geo_activate() {
	pratcom_geo_add_rewrite();
	flush_rewrite_rules( false );
	update_option( 'pratcom_geo_rw_version', PRATCOM_GEO_VERSION );
}
register_activation_hook( __FILE__, 'pratcom_geo_activate' );

function pratcom_geo_deactivate() {
	flush_rewrite_rules( false );
	delete_option( 'pratcom_geo_rw_version' );
	pratcom_geo_clear_cache();
}
register_deactivation_hook( __FILE__, 'pratcom_geo_deactivate' );

function pratcom_geo_requested_lang() {
	$default = pratcom_geo_default_lang();
	$qv      = get_query_var( 'pratcom_geo' );

	// Langue explicite dans la variable de requete (regle /xx/llms.txt).
	if ( $qv && '1' !== (string) $qv ) {
		return (string) $qv;
	}

	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	$path = '/' . trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );

	// /xx/llms.txt explicite dans le chemin brut.
	foreach ( pratcom_geo_langs() as $code ) {
		if ( $code !== $default && '/' . $code . '/llms.txt' === $path ) {
			return $code;
		}
	}

	// Endpoint generique : /llms.txt, ou /xx/llms.txt deja reecrit par WPML en
	// /llms.txt (prefixe retire), ou ?pratcom_geo=1. On utilise la langue que
	// WPML a resolue pour CETTE requete, pas la langue par defaut.
	if ( $qv || '/llms.txt' === $path ) {
		$current = apply_filters( 'wpml_current_language', $default );
		return $current ? $current : $default;
	}

	return null;
}

function pratcom_geo_no_canonical( $redirect_url, $requested_url ) {
	if ( null !== pratcom_geo_requested_lang() ) {
		return false;
	}
	return $redirect_url;
}
add_filter( 'redirect_canonical', 'pratcom_geo_no_canonical', 10, 2 );

function pratcom_geo_output() {
	$lang = pratcom_geo_requested_lang();
	if ( null === $lang ) {
		return;
	}
	if ( ! in_array( $lang, pratcom_geo_langs(), true ) ) {
		$lang = pratcom_geo_default_lang();
	}
	$body = pratcom_geo_get_cached( $lang );
	if ( ! headers_sent() ) {
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Cache-Control: public, max-age=3600' );
	}
	echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit;
}
add_action( 'template_redirect', 'pratcom_geo_output', 0 );

/* =========================================================================
 * 3. Cache (transient)
 * ====================================================================== */

function pratcom_geo_get_cached( $lang ) {
	$key    = 'pratcom_geo_llms_' . $lang;
	$cached = get_transient( $key );
	if ( is_string( $cached ) && '' !== $cached ) {
		return $cached;
	}
	$body = pratcom_geo_render( $lang );
	set_transient( $key, $body, (int) apply_filters( 'pratcom_geo_cache_ttl', 12 * HOUR_IN_SECONDS ) );
	return $body;
}

function pratcom_geo_clear_cache() {
	foreach ( pratcom_geo_langs() as $lang ) {
		delete_transient( 'pratcom_geo_llms_' . $lang );
	}
}
add_action( 'save_post', 'pratcom_geo_clear_cache' );
add_action( 'deleted_post', 'pratcom_geo_clear_cache' );
add_action( 'transition_post_status', 'pratcom_geo_clear_cache' );
add_action( 'edited_term', 'pratcom_geo_clear_cache' );
add_action( 'created_term', 'pratcom_geo_clear_cache' );
add_action( 'delete_term', 'pratcom_geo_clear_cache' );

/* =========================================================================
 * 4. Nettoyage du texte (regle : aucun tiret cadratin)
 * ====================================================================== */

function pratcom_geo_clean( $text ) {
	$text = wp_strip_all_tags( (string) $text );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	// Tirets longs (U+2012 a U+2015), signe moins (U+2212), tirets de quadratin
	// (U+2E3A, U+2E3B) remplaces par une virgule.
	$text = preg_replace( '/\s*[\x{2012}\x{2013}\x{2014}\x{2015}\x{2212}\x{2E3A}\x{2E3B}]\s*/u', ', ', $text );
	$text = str_replace( '--', ', ', $text );
	$text = preg_replace( '/\s+/u', ' ', $text );
	$text = preg_replace( '/\s+,/u', ',', $text );
	$text = preg_replace( '/,(?:\s*,)+/u', ',', $text );
	return trim( $text, " \t\n\r\0\x0B" );
}

function pratcom_geo_trim_desc( $text, $max = 250 ) {
	$text = pratcom_geo_clean( $text );
	if ( '' === $text ) {
		return '';
	}
	if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $max ) {
		$text  = mb_substr( $text, 0, $max );
		$space = mb_strrpos( $text, ' ' );
		if ( $space && $space > 60 ) {
			$text = mb_substr( $text, 0, $space );
		}
		$text = rtrim( $text, " ,;:." ) . '...';
	}
	return $text;
}

/* =========================================================================
 * 5. Donnees + traduction WPML
 * ====================================================================== */

function pratcom_geo_pub( $post ) {
	return ( $post instanceof WP_Post && 'publish' === $post->post_status ) ? $post : null;
}

function pratcom_geo_oid( $id, $type, $lang ) {
	$id = (int) $id;
	if ( ! $id ) {
		return 0;
	}
	if ( has_filter( 'wpml_object_id' ) ) {
		$translated = apply_filters( 'wpml_object_id', $id, $type, false, $lang );
		if ( $translated ) {
			return (int) $translated;
		}
		return ( $lang === pratcom_geo_default_lang() ) ? $id : 0;
	}
	return $id;
}

function pratcom_geo_is_noindex( $id ) {
	return '1' === (string) get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true );
}

function pratcom_geo_children( $parent_id ) {
	if ( ! $parent_id ) {
		return array();
	}
	$query = new WP_Query(
		array(
			'post_type'        => 'page',
			'post_parent'      => $parent_id,
			'post_status'      => 'publish',
			'posts_per_page'   => -1,
			'orderby'          => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
			'no_found_rows'    => true,
			'suppress_filters' => false,
		)
	);
	return $query->posts;
}

function pratcom_geo_top_pages() {
	$query = new WP_Query(
		array(
			'post_type'        => 'page',
			'post_parent'      => 0,
			'post_status'      => 'publish',
			'posts_per_page'   => -1,
			'orderby'          => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
			'no_found_rows'    => true,
			'suppress_filters' => false,
		)
	);
	return $query->posts;
}

function pratcom_geo_post_desc( $id ) {
	$desc = (string) get_post_meta( $id, '_yoast_wpseo_metadesc', true );
	if ( '' === $desc ) {
		$post = get_post( $id );
		if ( $post ) {
			$desc = ( '' !== $post->post_excerpt )
				? $post->post_excerpt
				: wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 32, '' );
		}
	}
	return $desc;
}

function pratcom_geo_is_legal_slug( $slug ) {
	$patterns = apply_filters(
		'pratcom_geo_legal_slugs',
		array(
			'politique-de-confidentialite', 'politique-confidentialite', 'confidentialite',
			'politique-relative-aux-temoins', 'temoins', 'cookies', 'cookie-policy',
			'conditions-utilisation', 'conditions-generales', 'conditions', 'mentions-legales',
			'plan-du-site', 'privacy-policy', 'privacy', 'terms', 'terms-of-service',
			'terms-of-use', 'terms-and-conditions', 'legal', 'sitemap', 'accessibilite', 'accessibility',
		)
	);
	$slug = strtolower( $slug );
	foreach ( $patterns as $pattern ) {
		if ( $slug === $pattern || false !== strpos( $slug, $pattern ) ) {
			return true;
		}
	}
	return false;
}

function pratcom_geo_line( $title, $url, $desc, $sep ) {
	$title = trim( $title );
	$url   = esc_url_raw( $url );
	if ( '' === $title || '' === $url ) {
		return null;
	}
	return ( '' !== $desc )
		? '- [' . $title . '](' . $url . ')' . $sep . $desc
		: '- [' . $title . '](' . $url . ')';
}

function pratcom_geo_entry( $id, $type, $lang, $sep, $suffix = '' ) {
	$tid = pratcom_geo_oid( $id, $type, $lang );
	if ( ! $tid ) {
		return null;
	}
	if ( 'category' === $type ) {
		$url = get_term_link( $tid, 'category' );
		if ( is_wp_error( $url ) ) {
			return null;
		}
		$term  = get_term( $tid, 'category' );
		$title = $term ? $term->name : '';
		$desc  = $term ? $term->description : '';
		if ( '' === $desc ) {
			$desc = (string) get_term_meta( $tid, '_yoast_wpseo_metadesc', true );
		}
	} else {
		if ( 'publish' !== get_post_status( $tid ) ) {
			return null;
		}
		$url   = get_permalink( $tid );
		$title = get_the_title( $tid );
		$desc  = pratcom_geo_post_desc( $tid );
	}
	$title = pratcom_geo_clean( $title ) . $suffix;
	$desc  = pratcom_geo_trim_desc( $desc, 250 );
	return pratcom_geo_line( $title, $url, $desc, $sep );
}

function pratcom_geo_section( $heading, $lines ) {
	$lines = array_values(
		array_filter(
			$lines,
			static function ( $line ) {
				return null !== $line && '' !== $line;
			}
		)
	);
	if ( empty( $lines ) ) {
		return null;
	}
	return '## ' . pratcom_geo_clean( $heading ) . "\n\n" . implode( "\n", $lines );
}

function pratcom_geo_label( $key, $lang ) {
	// Etiquettes generiques (les sections de pages prennent le titre de la page).
	$labels = array(
		'articles' => 'Articles',
		'pages'    => 'Pages',
		'optional' => 'Optional',
	);
	return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
}

/* =========================================================================
 * 6. Intro auto (titre = nom du site, resume = Yoast/slogan)
 * ====================================================================== */

function pratcom_geo_intro_summary( $lang, $front_id ) {
	$summary = '';
	$front_t = pratcom_geo_oid( $front_id, 'page', $lang );
	if ( $front_t ) {
		$summary = (string) get_post_meta( $front_t, '_yoast_wpseo_metadesc', true );
	}
	if ( '' === $summary ) {
		$titles = get_option( 'wpseo_titles' );
		if ( is_array( $titles ) && ! empty( $titles['metadesc-home-wpseo'] ) ) {
			$summary = (string) $titles['metadesc-home-wpseo'];
		}
	}
	if ( '' === $summary ) {
		$summary = (string) get_bloginfo( 'description' );
	}
	return $summary;
}


/* =========================================================================
 * 7. Reglages (option pratcom_geo_settings)
 * ====================================================================== */

function pratcom_geo_default_settings() {
	return array(
		'orphan_sections' => 0, // Pages dont le parent n'est pas publie : desactive par defaut.
	);
}

function pratcom_geo_setting( $key ) {
	$settings = get_option( 'pratcom_geo_settings', array() );
	$settings = wp_parse_args( is_array( $settings ) ? $settings : array(), pratcom_geo_default_settings() );
	return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
}

/* =========================================================================
 * 8. Sections des pages dont le parent n'est pas publie (option)
 * ====================================================================== */

/**
 * Pages publiees dont la page parente existe mais n'est pas publiee
 * (brouillon, privee, en attente, planifiee), regroupees par parent. Un parent
 * a la corbeille est ignore : WordPress donne alors aux enfants une URL en
 * "slug__trashed/", inutilisable a proposer aux IA.
 * Chaque enfant retenu entraine aussi ses propres enfants publies (un niveau).
 * A appeler dans la langue par defaut.
 *
 * @return array Liste de array( 'parent' => int, 'children' => int[] ).
 */
function pratcom_geo_orphan_groups( $exclude, $skip_ids ) {
	$query = new WP_Query(
		array(
			'post_type'           => 'page',
			'post_status'         => 'publish',
			'post_parent__not_in' => array( 0 ),
			'posts_per_page'      => -1,
			'orderby'             => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
			'no_found_rows'       => true,
			'suppress_filters'    => false,
		)
	);

	$by_parent = array();
	foreach ( $query->posts as $page ) {
		$id  = (int) $page->ID;
		$pid = (int) $page->post_parent;
		if ( in_array( $id, $skip_ids, true ) || in_array( $id, $exclude, true ) || in_array( $pid, $exclude, true ) ) {
			continue;
		}
		if ( pratcom_geo_is_noindex( $id ) ) {
			continue;
		}
		$parent = get_post( $pid );
		if ( ! $parent instanceof WP_Post || in_array( $parent->post_status, array( 'publish', 'trash', 'auto-draft', 'inherit' ), true ) ) {
			continue;
		}
		$by_parent[ $pid ][] = $id;
	}
	if ( empty( $by_parent ) ) {
		return array();
	}

	// Ordre des sections : ordre du menu puis titre du parent.
	$parents = array_keys( $by_parent );
	usort(
		$parents,
		static function ( $a, $b ) {
			$pa = get_post( $a );
			$pb = get_post( $b );
			if ( (int) $pa->menu_order !== (int) $pb->menu_order ) {
				return (int) $pa->menu_order - (int) $pb->menu_order;
			}
			return strcasecmp( (string) $pa->post_title, (string) $pb->post_title );
		}
	);

	$groups = array();
	foreach ( $parents as $pid ) {
		$ids = array();
		foreach ( $by_parent[ $pid ] as $kid ) {
			$ids[] = $kid;
			// Un seul niveau de recursion : les enfants publies de l'enfant.
			foreach ( pratcom_geo_children( $kid ) as $grand ) {
				$gid = (int) $grand->ID;
				if ( pratcom_geo_is_noindex( $gid ) || in_array( $gid, $exclude, true ) || in_array( $gid, $ids, true ) ) {
					continue;
				}
				$ids[] = $gid;
			}
		}
		$groups[] = array(
			'parent'   => $pid,
			'children' => $ids,
		);
	}
	return $groups;
}

/**
 * Titre de section pour un parent non publie : titre de sa traduction dans la
 * langue cible, sinon titre dans la langue par defaut, sinon slug capitalise.
 * Chaine vide si rien de tout ca : les enfants vont alors dans la section Pages.
 * On lit post_title directement pour eviter le prefixe "Prive :" de get_the_title.
 */
function pratcom_geo_orphan_heading( $parent_id, $lang ) {
	$title = '';
	$tid   = pratcom_geo_oid( $parent_id, 'page', $lang );
	if ( $tid && $tid !== (int) $parent_id ) {
		$tp    = get_post( $tid );
		$title = $tp ? (string) $tp->post_title : '';
	}
	$parent = get_post( $parent_id );
	if ( '' === trim( $title ) && $parent ) {
		$title = (string) $parent->post_title;
	}
	if ( '' === trim( $title ) && $parent && '' !== $parent->post_name ) {
		$title = ucfirst( str_replace( '-', ' ', urldecode( (string) $parent->post_name ) ) );
	}
	return trim( $title );
}

/* =========================================================================
 * 9. Rendu du fichier (detection automatique)
 * ====================================================================== */

function pratcom_geo_render( $lang ) {
	$default = pratcom_geo_default_lang();
	$sep     = ( 'en' === $lang ) ? ': ' : ' : ';
	$origin  = apply_filters( 'wpml_current_language', $default );

	/* --- Phase 1 : resoudre la structure dans la LANGUE PAR DEFAUT --- */
	do_action( 'wpml_switch_language', $default );

	$front_id   = ( 'page' === get_option( 'show_on_front' ) ) ? (int) get_option( 'page_on_front' ) : 0;
	$posts_id   = (int) get_option( 'page_for_posts' );
	$privacy_id = (int) get_option( 'wp_page_for_privacy_policy' );
	$exclude    = array_map( 'intval', (array) apply_filters( 'pratcom_geo_exclude_ids', array() ) );

	$hier       = array();
	$leaf_pages = array();
	$leaf_legal = array();

	foreach ( pratcom_geo_top_pages() as $page ) {
		$id = (int) $page->ID;
		if ( $id === $front_id || $id === $posts_id || in_array( $id, $exclude, true ) ) {
			continue;
		}
		if ( pratcom_geo_is_noindex( $id ) ) {
			continue;
		}

		$kid_ids = array();
		foreach ( pratcom_geo_children( $id ) as $child ) {
			if ( pratcom_geo_is_noindex( $child->ID ) || in_array( (int) $child->ID, $exclude, true ) ) {
				continue;
			}
			$kid_ids[] = (int) $child->ID;
		}

		if ( ! empty( $kid_ids ) ) {
			$hier[] = array(
				'top'      => $id,
				'children' => $kid_ids,
			);
		} elseif ( $id === $privacy_id || pratcom_geo_is_legal_slug( $page->post_name ) ) {
			$leaf_legal[] = $id;
		} else {
			$leaf_pages[] = $id;
		}
	}

	// Option : pages publiees dont le parent n'est pas publie (ex. guides sous
	// une page hub encore en brouillon). Desactivee par defaut.
	$orphans = array();
	if ( pratcom_geo_setting( 'orphan_sections' ) ) {
		$orphans = pratcom_geo_orphan_groups( $exclude, array_filter( array( $front_id, $posts_id ) ) );
	}

	$cat_ids = array();
	$cats    = get_terms(
		array(
			'taxonomy'   => 'category',
			'hide_empty' => true,
			'orderby'    => 'count',
			'order'      => 'DESC',
		)
	);
	if ( is_array( $cats ) ) {
		foreach ( $cats as $cat ) {
			$cat_ids[] = (int) $cat->term_id;
		}
	}

	$recent = new WP_Query(
		array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => (int) apply_filters( 'pratcom_geo_recent_count', 10 ),
			'orderby'             => 'date',
			'order'               => 'DESC',
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'suppress_filters'    => false,
		)
	);
	$recent_ids = wp_list_pluck( $recent->posts, 'ID' );

	/* --- Phase 2 : rendre dans la LANGUE CIBLE --- */
	do_action( 'wpml_switch_language', $lang );

	$intro = apply_filters(
		'pratcom_geo_intro',
		array(
			'title'   => (string) get_bloginfo( 'name' ),
			'summary' => pratcom_geo_intro_summary( $lang, $front_id ),
			'body'    => '',
		),
		$lang
	);

	$parts   = array();
	$parts[] = '# ' . pratcom_geo_clean( $intro['title'] );
	if ( '' !== trim( (string) $intro['summary'] ) ) {
		$parts[] = '> ' . pratcom_geo_clean( $intro['summary'] );
	}
	if ( '' !== trim( (string) $intro['body'] ) ) {
		$parts[] = pratcom_geo_clean( $intro['body'] );
	}

	// Chaque section : array( 'id' => ..., 'heading' => ..., 'lines' => array() ).
	$sections = array();

	// Sections deduites des pages parentes (ex. Services, Pratcom Connect).
	foreach ( $hier as $section ) {
		$top_t = pratcom_geo_oid( $section['top'], 'page', $lang );
		if ( ! $top_t ) {
			continue;
		}
		$lines   = array();
		$lines[] = pratcom_geo_entry( $section['top'], 'page', $lang, $sep );
		foreach ( $section['children'] as $kid ) {
			$lines[] = pratcom_geo_entry( $kid, 'page', $lang, $sep );
		}
		$sections[] = array(
			'id'      => 'parent-' . $section['top'],
			'heading' => get_the_title( $top_t ),
			'lines'   => $lines,
		);
	}

	// Sections des parents non publies (option) : pas de ligne pour le parent.
	// Parent sans titre ni slug : ses enfants rejoignent la section Pages.
	$orphan_leaves = array();
	foreach ( $orphans as $group ) {
		$heading = pratcom_geo_orphan_heading( $group['parent'], $lang );
		if ( '' === $heading ) {
			$orphan_leaves = array_merge( $orphan_leaves, $group['children'] );
			continue;
		}
		$lines = array();
		foreach ( $group['children'] as $kid ) {
			$lines[] = pratcom_geo_entry( $kid, 'page', $lang, $sep );
		}
		$sections[] = array(
			'id'      => 'unpublished-parent-' . $group['parent'],
			'heading' => $heading,
			'lines'   => $lines,
		);
	}

	// Articles : index + categories + articles recents.
	$lines = array();
	if ( $posts_id ) {
		$lines[] = pratcom_geo_entry( $posts_id, 'page', $lang, $sep );
	}
	foreach ( $cat_ids as $tid ) {
		$lines[] = pratcom_geo_entry( $tid, 'category', $lang, $sep );
	}
	foreach ( $recent_ids as $pid ) {
		$lines[] = pratcom_geo_entry( $pid, 'post', $lang, $sep );
	}
	$articles_heading = pratcom_geo_label( 'articles', $lang );
	if ( $posts_id ) {
		$posts_t = pratcom_geo_oid( $posts_id, 'page', $lang );
		if ( $posts_t ) {
			$articles_heading = get_the_title( $posts_t );
		}
	}
	$sections[] = array(
		'id'      => 'articles',
		'heading' => $articles_heading,
		'lines'   => $lines,
	);

	// Pages (feuilles de premier niveau : a propos, contact, etc.).
	$lines = array();
	foreach ( array_merge( $leaf_pages, $orphan_leaves ) as $id ) {
		$lines[] = pratcom_geo_entry( $id, 'page', $lang, $sep );
	}
	$sections[] = array(
		'id'      => 'pages',
		'heading' => pratcom_geo_label( 'pages', $lang ),
		'lines'   => $lines,
	);

	// Sections croisees vers les autres langues.
	foreach ( pratcom_geo_other_langs( $lang ) as $other ) {
		$suffix  = ' (' . strtoupper( $other ) . ')';
		$landing = array();
		if ( $front_id ) {
			$landing[] = $front_id;
		}
		foreach ( $hier as $section ) {
			$landing[] = $section['top'];
		}
		if ( $posts_id ) {
			$landing[] = $posts_id;
		}
		foreach ( $leaf_pages as $id ) {
			$landing[] = $id;
		}
		// On bascule dans la langue cible pour que get_permalink rende les bons
		// slugs traduits (un slug peut differer entre les langues, ex. a-propos / about).
		do_action( 'wpml_switch_language', $other );
		$lines = array();
		foreach ( $landing as $id ) {
			$lines[] = pratcom_geo_entry( $id, 'page', $other, $sep, $suffix );
		}
		do_action( 'wpml_switch_language', $lang );
		$sections[] = array(
			'id'      => 'lang-' . $other,
			'heading' => pratcom_geo_lang_name( $other ),
			'lines'   => $lines,
		);
	}

	// Optional : pages legales et utilitaires.
	$lines = array();
	foreach ( $leaf_legal as $id ) {
		$lines[] = pratcom_geo_entry( $id, 'page', $lang, $sep );
	}
	$sections[] = array(
		'id'      => 'optional',
		'heading' => pratcom_geo_label( 'optional', $lang ),
		'lines'   => $lines,
	);

	/**
	 * Permet a un site d'ajouter, retirer ou reordonner des sections sans
	 * toucher au plugin. Chaque section : array( 'heading' => 'Guides',
	 * 'lines' => array( '- [Titre](URL) : description', ... ) ). La cle 'id'
	 * est informative. Une section sans ligne n'est pas rendue.
	 */
	$sections = apply_filters( 'pratcom_geo_sections', $sections, $lang );

	foreach ( (array) $sections as $section ) {
		if ( ! is_array( $section ) || ! isset( $section['heading'] ) ) {
			continue;
		}
		$parts[] = pratcom_geo_section( $section['heading'], isset( $section['lines'] ) ? (array) $section['lines'] : array() );
	}

	do_action( 'wpml_switch_language', $origin );

	$doc = '';
	foreach ( $parts as $part ) {
		if ( null === $part || '' === $part ) {
			continue;
		}
		$doc .= $part . "\n\n";
	}
	return rtrim( $doc ) . "\n";
}

/* =========================================================================
 * 10. Mises a jour depuis les releases GitHub publiques
 *     Le plugin lit un petit manifeste public (update.json sur la branche
 *     main du depot pratcom/pratcom-geo). Le manifeste pointe vers le zip
 *     attache a une release GitHub. Seule une release publiee ET inscrite
 *     dans le manifeste est proposee aux sites : un simple push sur main ne
 *     part plus chez les clients. Aucun jeton, aucune API limitee
 *     (raw.githubusercontent.com et github.com/releases/download).
 *     Branche sur le hook natif update_plugins_github.com (en-tete Update URI).
 * ====================================================================== */

if ( ! defined( 'PRATCOM_GEO_REPO' ) ) {
	define( 'PRATCOM_GEO_REPO', 'pratcom/pratcom-geo' );
}
if ( ! defined( 'PRATCOM_GEO_MANIFEST' ) ) {
	define( 'PRATCOM_GEO_MANIFEST', 'https://raw.githubusercontent.com/' . PRATCOM_GEO_REPO . '/main/update.json' );
}

function pratcom_geo_basename() {
	return plugin_basename( __FILE__ );
}

/**
 * Manifeste distant, en cache 6 h (1 h en cas d'echec pour ne pas marteler).
 *
 * @param bool $force Ignorer le cache.
 * @return array Manifeste decode, ou tableau vide.
 */
function pratcom_geo_manifest( $force = false ) {
	if ( ! $force ) {
		$cached = get_transient( 'pratcom_geo_manifest' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}
	$url  = (string) apply_filters( 'pratcom_geo_manifest_url', PRATCOM_GEO_MANIFEST );
	$resp = wp_remote_get(
		add_query_arg( 'ts', time(), $url ),
		array(
			'timeout' => 10,
			'headers' => array( 'Accept' => 'application/json' ),
		)
	);
	$data = array();
	if ( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ) {
		$json = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( is_array( $json ) && ! empty( $json['version'] ) && ! empty( $json['download_url'] ) ) {
			$data = $json;
		}
	}
	set_transient( 'pratcom_geo_manifest', $data, empty( $data ) ? HOUR_IN_SECONDS : 6 * HOUR_IN_SECONDS );
	update_option( 'pratcom_geo_last_check', time(), false );
	return $data;
}

function pratcom_geo_update_data( $update, $plugin_data, $plugin_file ) {
	if ( pratcom_geo_basename() !== $plugin_file ) {
		return $update;
	}
	$m = pratcom_geo_manifest();
	if ( empty( $m ) ) {
		return $update;
	}
	return array(
		'slug'         => 'pratcom-geo',
		'version'      => (string) $m['version'],
		'url'          => 'https://github.com/' . PRATCOM_GEO_REPO,
		'package'      => (string) $m['download_url'],
		'tested'       => isset( $m['tested'] ) ? (string) $m['tested'] : '',
		'requires'     => isset( $m['requires'] ) ? (string) $m['requires'] : '',
		'requires_php' => isset( $m['requires_php'] ) ? (string) $m['requires_php'] : '',
	);
}
add_filter( 'update_plugins_github.com', 'pratcom_geo_update_data', 10, 3 );

function pratcom_geo_plugin_info( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || empty( $args->slug ) || 'pratcom-geo' !== $args->slug ) {
		return $result;
	}
	$m        = pratcom_geo_manifest();
	$sections = array(
		'description' => 'Genere automatiquement /llms.txt a partir du contenu publie. Reglages : Reglages > Pratcom GEO. Mises a jour depuis les releases de https://github.com/' . PRATCOM_GEO_REPO,
	);
	if ( ! empty( $m['changelog'] ) ) {
		$sections['changelog'] = wp_kses_post( (string) $m['changelog'] );
	}
	return (object) array(
		'name'          => 'Pratcom GEO',
		'slug'          => 'pratcom-geo',
		'version'       => ! empty( $m['version'] ) ? (string) $m['version'] : PRATCOM_GEO_VERSION,
		'author'        => '<a href="https://pratcom.net/">Pratcom Media</a>',
		'homepage'      => 'https://github.com/' . PRATCOM_GEO_REPO,
		'download_link' => ! empty( $m['download_url'] ) ? (string) $m['download_url'] : '',
		'requires'      => isset( $m['requires'] ) ? (string) $m['requires'] : '',
		'tested'        => isset( $m['tested'] ) ? (string) $m['tested'] : '',
		'requires_php'  => isset( $m['requires_php'] ) ? (string) $m['requires_php'] : '',
		'last_updated'  => isset( $m['released'] ) ? (string) $m['released'] : '',
		'sections'      => $sections,
	);
}
add_filter( 'plugins_api', 'pratcom_geo_plugin_info', 10, 3 );

/**
 * Filet de securite : si un zip s'extrait sous un autre nom (pratcom-geo-main,
 * pratcom-geo-1.1.0...), on le renomme en pratcom-geo pour ne pas creer un
 * deuxieme plugin. Sans effet avec le zip de release (deja nomme pratcom-geo).
 */
function pratcom_geo_fix_source_dir( $source, $remote_source, $upgrader, $args = array() ) {
	if ( 0 !== strpos( basename( untrailingslashit( $source ) ), 'pratcom-geo' ) || ! file_exists( trailingslashit( $source ) . 'pratcom-geo.php' ) ) {
		return $source;
	}
	global $wp_filesystem;
	$desired = trailingslashit( $remote_source ) . 'pratcom-geo';
	if ( untrailingslashit( $source ) === $desired ) {
		return $source;
	}
	if ( $wp_filesystem && $wp_filesystem->move( untrailingslashit( $source ), $desired, true ) ) {
		return trailingslashit( $desired );
	}
	return $source;
}
add_filter( 'upgrader_source_selection', 'pratcom_geo_fix_source_dir', 10, 4 );

function pratcom_geo_after_update() {
	delete_transient( 'pratcom_geo_manifest' );
	delete_transient( 'pratcom_geo_remote_version' ); // Cache de la 1.0.x.
}
add_action( 'upgrader_process_complete', 'pratcom_geo_after_update' );

/* --- Mises a jour automatiques : on s'appuie sur le reglage natif de WordPress
 *     (option auto_update_plugins, le lien "Activer les mises a jour auto" de la
 *     liste des extensions). Active une seule fois a la premiere installation de
 *     la 1.1.0 ; ensuite le choix fait dans la liste ou dans nos reglages est respecte. */

function pratcom_geo_auto_update_enabled() {
	$list = (array) get_site_option( 'auto_update_plugins', array() );
	return in_array( pratcom_geo_basename(), $list, true );
}

function pratcom_geo_set_auto_update( $on ) {
	$list = (array) get_site_option( 'auto_update_plugins', array() );
	$base = pratcom_geo_basename();
	$list = array_values( array_diff( $list, array( $base ) ) );
	if ( $on ) {
		$list[] = $base;
	}
	update_site_option( 'auto_update_plugins', $list );
}

function pratcom_geo_first_setup() {
	if ( false !== get_option( 'pratcom_geo_settings', false ) ) {
		return;
	}
	add_option( 'pratcom_geo_settings', pratcom_geo_default_settings() );
	if ( (bool) apply_filters( 'pratcom_geo_default_auto_update', true ) ) {
		pratcom_geo_set_auto_update( true );
	}
}
add_action( 'admin_init', 'pratcom_geo_first_setup' );
register_activation_hook( __FILE__, 'pratcom_geo_first_setup' );

/* =========================================================================
 * 11. Page de reglages : Reglages > Pratcom GEO
 * ====================================================================== */

function pratcom_geo_admin_menu() {
	add_options_page( 'Pratcom GEO', 'Pratcom GEO', 'manage_options', 'pratcom-geo', 'pratcom_geo_settings_page' );
}
add_action( 'admin_menu', 'pratcom_geo_admin_menu' );

function pratcom_geo_action_links( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=pratcom-geo' ) ) . '">Réglages</a>' );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'pratcom_geo_action_links' );

function pratcom_geo_sanitize_settings( $input ) {
	$input = is_array( $input ) ? $input : array();
	return array(
		'orphan_sections' => empty( $input['orphan_sections'] ) ? 0 : 1,
	);
}

function pratcom_geo_register_settings() {
	register_setting(
		'pratcom_geo',
		'pratcom_geo_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'pratcom_geo_sanitize_settings',
			'default'           => pratcom_geo_default_settings(),
		)
	);
}
add_action( 'admin_init', 'pratcom_geo_register_settings' );

// Tout changement de reglage regenere llms.txt.
add_action( 'update_option_pratcom_geo_settings', 'pratcom_geo_clear_cache' );
add_action( 'add_option_pratcom_geo_settings', 'pratcom_geo_clear_cache' );

function pratcom_geo_handle_actions() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Accès refusé.' );
	}
	check_admin_referer( 'pratcom_geo_action' );
	$do  = isset( $_POST['pratcom_geo_do'] ) ? sanitize_key( wp_unslash( $_POST['pratcom_geo_do'] ) ) : '';
	$msg = '';
	if ( 'auto_update' === $do ) {
		pratcom_geo_set_auto_update( ! empty( $_POST['pratcom_geo_auto_update'] ) );
		$msg = 'auto';
	} elseif ( 'check' === $do ) {
		pratcom_geo_manifest( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$msg = 'checked';
	} elseif ( 'flush' === $do ) {
		pratcom_geo_clear_cache();
		$msg = 'flushed';
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=pratcom-geo&pratcom_geo_msg=' . $msg ) );
	exit;
}
add_action( 'admin_post_pratcom_geo_action', 'pratcom_geo_handle_actions' );

function pratcom_geo_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$m       = pratcom_geo_manifest();
	$remote  = ! empty( $m['version'] ) ? (string) $m['version'] : '';
	$last    = (int) get_option( 'pratcom_geo_last_check', 0 );
	$notices = array(
		'auto'    => 'Réglage des mises à jour automatiques enregistré.',
		'checked' => 'Vérification des mises à jour effectuée.',
		'flushed' => 'Cache de llms.txt vidé : le fichier sera régénéré à la prochaine visite.',
	);
	$msg = isset( $_GET['pratcom_geo_msg'] ) ? sanitize_key( wp_unslash( $_GET['pratcom_geo_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$urls = array();
	foreach ( pratcom_geo_langs() as $code ) {
		if ( pratcom_geo_default_lang() === $code ) {
			$urls[] = home_url( '/llms.txt' );
			continue;
		}
		// URL de langue telle que WPML la construit (le repertoire peut differer du code, ex. en-us -> /en/).
		$u      = apply_filters( 'wpml_permalink', home_url( '/llms.txt' ), $code, true );
		$urls[] = ( $u && home_url( '/llms.txt' ) !== $u ) ? $u : home_url( '/' . $code . '/llms.txt' );
	}
	?>
	<div class="wrap">
		<h1>Pratcom GEO</h1>
		<?php if ( isset( $notices[ $msg ] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notices[ $msg ] ); ?></p></div>
		<?php endif; ?>
		<p>Fichiers générés :
			<?php foreach ( $urls as $u ) : ?>
				<a href="<?php echo esc_url( $u ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( wp_parse_url( $u, PHP_URL_PATH ) ); ?></code></a>
			<?php endforeach; ?>
		</p>

		<h2>Contenu de llms.txt</h2>
		<form method="post" action="options.php">
			<?php settings_fields( 'pratcom_geo' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Pages dont le parent n'est pas publié</th>
					<td>
						<label>
							<input type="checkbox" name="pratcom_geo_settings[orphan_sections]" value="1" <?php checked( (bool) pratcom_geo_setting( 'orphan_sections' ) ); ?> />
							Lister les pages publiées dont la page parente est un brouillon, privée ou en attente
						</label>
						<p class="description">Une section par page parente, titrée d'après cette page (traduction WPML si elle existe), sans lien vers la page parente elle-même. Exemple : des guides publiés sous une page Guides encore en brouillon. Désactivé par défaut : ces pages n'apparaissent alors nulle part dans llms.txt.</p>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Enregistrer' ); ?>
		</form>

		<h2>Mises à jour</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'pratcom_geo_action' ); ?>
			<input type="hidden" name="action" value="pratcom_geo_action" />
			<input type="hidden" name="pratcom_geo_do" value="auto_update" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Version installée</th>
					<td><code><?php echo esc_html( PRATCOM_GEO_VERSION ); ?></code></td>
				</tr>
				<tr>
					<th scope="row">Dernière version publiée</th>
					<td>
						<code><?php echo esc_html( $remote ? $remote : 'inconnue' ); ?></code>
						<?php if ( $last ) : ?>
							<span class="description">(vérifié le <?php echo esc_html( wp_date( 'Y-m-d H:i', $last ) ); ?>)</span>
						<?php endif; ?>
						<p class="description">Source : releases publiques de <a href="https://github.com/<?php echo esc_attr( PRATCOM_GEO_REPO ); ?>/releases" target="_blank" rel="noopener">github.com/<?php echo esc_html( PRATCOM_GEO_REPO ); ?></a>. Aucun téléversement manuel requis.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Mises à jour automatiques</th>
					<td>
						<label>
							<input type="checkbox" name="pratcom_geo_auto_update" value="1" <?php checked( pratcom_geo_auto_update_enabled() ); ?> />
							Installer automatiquement les nouvelles versions publiées
						</label>
						<p class="description">Même réglage que le lien « Activer les mises à jour auto » de la liste des extensions. Sinon, la mise à jour s'affiche dans Extensions et se fait en un clic.</p>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Enregistrer', 'secondary', 'submit', false ); ?>
		</form>
		<div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
				<?php wp_nonce_field( 'pratcom_geo_action' ); ?>
				<input type="hidden" name="action" value="pratcom_geo_action" />
				<input type="hidden" name="pratcom_geo_do" value="check" />
				<?php submit_button( 'Vérifier les mises à jour maintenant', 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:8px">
				<?php wp_nonce_field( 'pratcom_geo_action' ); ?>
				<input type="hidden" name="action" value="pratcom_geo_action" />
				<input type="hidden" name="pratcom_geo_do" value="flush" />
				<?php submit_button( 'Régénérer llms.txt', 'secondary', 'submit', false ); ?>
			</form>
		</div>
	</div>
	<?php
}
