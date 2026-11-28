<?php
/** Plugin-owned metadata, independent of SEO vendors. @package DirectOpenAIArticleGenerator */

namespace DOAG;

defined( 'ABSPATH' ) || exit;

final class Post_Meta_Adapter implements SEO_Adapter {

	public function save( int $post_id, array $article ): void {
		foreach ( array( 'seo_title', 'meta_description', 'keywords' ) as $field ) {
			$key = '_doag_' . $field;
			if ( false === update_post_meta( $post_id, $key, wp_slash( $article[ $field ] ) ) &&
				( ! metadata_exists( 'post', $post_id, $key ) || get_post_meta( $post_id, $key, true ) !== $article[ $field ] ) ) {
				throw new \RuntimeException( 'Article metadata was not saved.' );
			}
		}
	}
}
