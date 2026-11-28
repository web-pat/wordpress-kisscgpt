<?php
/** Offline rendering regression, invoked from the integration fixture. @package DirectOpenAIArticleGenerator */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

return static function ( DOAG\Article_Service $service, array $input, callable $assert ): void {
	$answer  = 'https://example.test/an%20answer?part=a%2Fb&lang=en#here';
	$ipv6    = 'https://[2001:db8::1]/reference';
	$fixture = static function ( $data ) use ( $answer, $ipv6 ) {
		$data['content_html'] = "See https://example.test/inline for details.\n\nhttp://example.test/line\n\n<p>HTTPS://example.test/paragraph</p>"
			. '<a href="https://example.test/reference" title="Reference">Reference</a>'
			. "<a href=\"https://example.test/target\">\nhttps://example.test/label\n</a><p>$ipv6</p>";
		$data['faq']          = array( array( 'question' => '<em>Where [now]?</em>', 'answer' => $answer ) );
		return $data;
	};
	$input['include_faq'] = true;
	add_filter( 'doag_generated_article_data', $fixture );
	try {
		$id = $service->generate( $input );
	} finally {
		remove_filter( 'doag_generated_article_data', $fixture );
	}
	$assert( is_int( $id ) && $id > 0, 'Rendering fixture saved' );
	$hits    = 0;
	$handler = static function () use ( &$hits ) {
		++$hits;
		return 'Embedded fixture';
	};
	wp_embed_register_handler( 'doag_rendering_fixture', '~^https?://example\.test/~i', $handler, 1 );
	$shortcode_hits = 0;
	add_shortcode( '2001:db8::1', static function () use ( &$shortcode_hits ) {
		++$shortcode_hits;
		return 'IPv6 fixture';
	} );
	try {
		apply_filters( 'the_content', '<p>https://example.test/control</p>' );
		$assert( 1 === $hits, 'Offline embed handler detects ordinary WordPress autoembedding' );
		$stored = get_post( $id )->post_content;
		$assert( str_contains( $stored, 'See https://example.test/inline for details.' ), 'Inline URL remains ordinary unmodified text' );
		$assert( 1 === preg_match( '~<h2>Where &#0*91;now&#0*93;\?</h2>~', $stored ), 'FAQ markup stripped and shortcode brackets remain escaped' );
		$assert( 0 === preg_match( '~href="[^"]*[\[\]]~i', $stored ), 'Generated href attributes contain no literal shortcode brackets' );
		$output = apply_filters( 'the_content', $stored );
		$assert( 1 === $hits, 'Rendering the saved article and FAQ invokes no embed handler' );
		$assert( 0 === $shortcode_hits && 0 === preg_match( '~href="[^"]*[\[\]]~i', $output ), 'Rendering preserves neutralized href brackets without evaluating a shortcode' );
		$links = new WP_HTML_Tag_Processor( $output );
		$hrefs = array();
		while ( $links->next_tag( 'a' ) ) {
			$hrefs[] = $links->get_attribute( 'href' );
		}
		$assert( array( 'http://example.test/line', 'https://example.test/paragraph', 'https://example.test/reference', 'https://example.test/target', $ipv6, $answer ) === $hrefs, 'Only standalone body and FAQ URLs become links, with exact destinations including IPv6 and no nested anchors' );
		$text = html_entity_decode( wp_strip_all_tags( $output ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		foreach ( array( 'http://example.test/line', 'HTTPS://example.test/paragraph', 'https://example.test/label', $ipv6, $answer ) as $url ) {
			$assert( str_contains( $text, $url ), 'Rendered link label preserves URL: ' . $url );
		}
		$assert( str_contains( $output, 'href="https://example.test/reference"' ) && str_contains( $output, '>Reference</a>' ), 'Safe link retains destination and label' );
	} finally {
		remove_shortcode( '2001:db8::1' );
		wp_embed_unregister_handler( 'doag_rendering_fixture', 1 );
		wp_delete_post( $id, true );
	}
};
