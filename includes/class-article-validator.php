<?php
/** Treat model output and extension output as untrusted content. @package DirectOpenAIArticleGenerator */

namespace DOAG;

defined( 'ABSPATH' ) || exit;

final class Article_Validator {

	public static function clean( $article, array $input ): array|\WP_Error {
		$error = new \WP_Error( 'article', __( 'The generated article has an invalid structure or empty content. Please retry.', 'direct-openai-article-generator' ) );
		if ( ! is_array( $article ) ) {
			return $error;
		}
		$clean = array();
		foreach ( array(
			'title'            => 500,
			'content_html'     => 200000,
			'excerpt'          => 4000,
			'seo_title'        => 500,
			'meta_description' => 2000,
		) as $field => $limit ) {
			if ( ! isset( $article[ $field ] ) || ! is_string( $article[ $field ] ) || strlen( $article[ $field ] ) > $limit ) {
				return $error;
			}
			$clean[ $field ] = 'content_html' === $field ? self::html( $article[ $field ] ) : self::text( $article[ $field ] );
		}
		if ( '' === trim( $clean['title'] ) || '' === trim( wp_strip_all_tags( $clean['content_html'] ) ) ) {
			return $error;
		}
		if ( ! isset( $article['keywords'], $article['faq'] ) || ! is_array( $article['keywords'] ) || ! array_is_list( $article['keywords'] ) || ! is_array( $article['faq'] ) || ! array_is_list( $article['faq'] ) || count( $article['keywords'] ) > 50 || count( $article['faq'] ) > 20 ) {
			return $error;
		}
		$clean['keywords'] = array();
		foreach ( $article['keywords'] as $keyword ) {
			if ( ! is_string( $keyword ) || strlen( $keyword ) > 300 ) {
				return $error;
			}
			$keyword = self::text( $keyword );
			if ( '' !== $keyword ) {
				$clean['keywords'][] = $keyword;
			}
		}
		$clean['faq'] = array();
		foreach ( $article['faq'] as $faq ) {
			if ( ! is_array( $faq ) || ! isset( $faq['question'], $faq['answer'] ) || ! is_string( $faq['question'] ) || ! is_string( $faq['answer'] ) || strlen( $faq['question'] ) > 1000 || strlen( $faq['answer'] ) > 6000 ) {
				return $error;
			}
			if ( $input['include_faq'] ) {
				$clean['faq'][] = array(
					'question' => self::faq_text( $faq['question'] ),
					'answer'   => self::faq_text( $faq['answer'] ),
				);
			}
		}
		if ( ! $input['include_seo'] ) {
			$clean['seo_title'] = '';
		}
		if ( ! $input['include_meta'] ) {
			$clean['meta_description'] = '';
		}
		return $clean;
	}

	private static function text( string $text ): string {
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), sanitize_text_field( $text ) );
	}

	private static function faq_text( string $text ): string {
		// Protect literal percent signs while sanitize_text_field strips markup and whitespace.
		// Otherwise it deletes URL escapes such as %20. This also round-trips existing "%!".
		return str_replace( '%!', '%', self::text( str_replace( '%', '%!', $text ) ) );
	}

	/** Prepare the assembled article and FAQ for WordPress content filters. */
	public static function post_content( string $content ): string {
		$parts     = wp_html_split( wp_kses_post( $content ) );
		$in_anchor = false;
		$url       = '(https?://[^\s<>"]+)';
		foreach ( $parts as $i => $part ) {
			// Odd indexes contain complete tags, including all link attributes.
			if ( $i % 2 ) {
				if ( preg_match( '~^<(/?)a\b~i', $part, $tag ) ) {
					$in_anchor = '' === $tag[1];
				}
				continue;
			}
			if ( false === stripos( $part, 'http' ) ) {
				continue;
			}
			// WP_Embed recognizes a URL alone in a paragraph or on a complete source line.
			if ( 0 === strcasecmp( $parts[ $i - 1 ] ?? '', '<p>' ) && 0 === strcasecmp( $parts[ $i + 1 ] ?? '', '</p>' )
				&& preg_match( '~^(\s*)' . $url . '(\s*)$~i', $part, $paragraph ) ) {
				$parts[ $i ] = $paragraph[1] . self::url_label( $paragraph[2], $in_anchor ) . $paragraph[3];
				continue;
			}
			// A tag boundary is not a line boundary: require a newline on that side.
			$start       = 0 === $i ? '^' : '(?<=\n)';
			$end         = isset( $parts[ $i + 1 ] ) ? '(?=\n)' : '$';
			$parts[ $i ] = preg_replace_callback(
				'~' . $start . '([^\S\n]*)' . $url . '([^\S\n]*)' . $end . '~im',
				static function ( $line ) use ( $in_anchor ) {
					return $line[1] . self::url_label( $line[2], $in_anchor ) . $line[3];
				},
				$part
			);
		}
		return implode( '', $parts );
	}

	private static function url_label( string $url, bool $in_anchor ): string {
		$label = esc_html( $url );
		$href  = esc_url( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), array( 'http', 'https' ) );
		if ( $in_anchor || '' === $href ) {
			// Do not nest links or re-expose this standalone line to autoembed.
			return preg_replace( '~^(https?):~i', '$1&#58;', $label );
		}
		// esc_url retains IPv6 host brackets. Use KSES-style padded entities, not core's shortcode placeholders.
		$href = str_replace( array( '[', ']' ), array( '&#091;', '&#093;' ), $href );
		return '<a href="' . $href . '">' . $label . '</a>';
	}

	private static function html( string $html ): string {
		$allowed      = array_fill_keys( array( 'p', 'h2', 'h3', 'ul', 'ol', 'li', 'strong', 'em', 'blockquote', 'br' ), array() );
		$allowed['a'] = array(
			'href'  => true,
			'title' => true,
		);
		// Strip block comments and shortcode syntax to prevent dynamic rendering.
		$html = preg_replace( '/<!--[\s\S]*?(?:-->|$)/', '', $html );
		$html = force_balance_tags( wp_kses( wp_kses_post( $html ), $allowed, array( 'http', 'https', 'mailto' ) ) );
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $html );
	}
}
