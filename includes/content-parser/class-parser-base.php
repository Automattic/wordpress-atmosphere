<?php
/**
 * Base class for content parsers.
 *
 * Concrete parsers extend this instead of implementing the
 * Content_Parser interface directly, so the WordPress-coupling
 * (block-tree access, rendered HTML, image-blob uploads, grapheme
 * clamping) lives in one place rather than being re-derived by every
 * format.
 *
 * @package Atmosphere
 */

namespace Atmosphere\Content_Parser;

use Atmosphere\Transformer\Post;
use function Atmosphere\get_publishable_content;
use function Atmosphere\image_alts_from_rendered_html;
use function Atmosphere\publishable_content_cache_key;
use function Atmosphere\render_publishable_content;
use function Atmosphere\rendered_html_contains_image;
use function Atmosphere\sanitize_text;
use function Atmosphere\to_iso8601;
use function Atmosphere\truncate_graphemes;

\defined( 'ABSPATH' ) || exit;

/**
 * Shared helpers and sane defaults for content parsers.
 */
abstract class Parser_Base implements Content_Parser {

	/**
	 * Per-request cache of parsed block trees, keyed by the
	 * publishable-content cache key.
	 *
	 * `parse_blocks()` is not free and a parser commonly walks the tree
	 * more than once (e.g. once to collect images, once to build the
	 * record), so memoize it for the life of the request. Keyed via
	 * {@see \Atmosphere\publishable_content_cache_key()} — not the bare
	 * post ID — so gating state an integration folds into that key (an
	 * access level flipped mid-request, a preview override) recomputes
	 * here too instead of serving the block tree memoized under the
	 * earlier, more permissive decision.
	 *
	 * @var array<string,array>
	 */
	private static array $block_cache = array();

	/**
	 * Per-request cache of rendered HTML, keyed by the publishable-content
	 * cache key (see {@see self::$block_cache}).
	 *
	 * @var array<string,string>
	 */
	private static array $rendered_html_cache = array();

	/**
	 * Per-request cache of image block alt text, keyed by the
	 * publishable-content cache key (see {@see self::$block_cache}).
	 *
	 * @var array<string,array<int,string>>
	 */
	private static array $image_alts_cache = array();

	/**
	 * Clear parser caches.
	 *
	 * The cache assumes a post's content is stable for the life of a
	 * request. Tests that mutate post content and re-parse, or that
	 * reuse recycled post IDs, should call this between parses.
	 *
	 * @internal
	 * @return void
	 */
	public static function flush_block_cache(): void {
		self::$block_cache         = array();
		self::$rendered_html_cache = array();
		self::$image_alts_cache    = array();
	}

	/**
	 * Whether this parser can produce content for the given post.
	 *
	 * Defaults to true: most parsers can render something for any post.
	 * Block-tree formats should override this to require blocks.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return bool
	 */
	public function applies_to( \WP_Post $post ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return true;
	}

	/**
	 * Parsed block tree of the rendered post, memoized per request.
	 *
	 * Parsed from the rendered post, not from the saved markup, so content
	 * that render-time filters hide from visitors never reaches a parser.
	 * Each rendered block is wrapped in block comments again, under a prefix
	 * that is new on every render; blocks that render nothing are dropped.
	 * Block comments already in the output (like third-party text a
	 * shortcode prints) are neutralized before the prefix becomes `wp:`, so
	 * only the render's own comments parse as blocks. Attributes stay as
	 * saved; {@see self::saved_content_survives_rendering()} catches a block
	 * a plugin replaces with other output.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return array Parsed blocks from parse_blocks().
	 */
	final protected function get_blocks( \WP_Post $post ): array {
		$key = publishable_content_cache_key( $post );

		if ( isset( self::$block_cache[ $key ] ) ) {
			return self::$block_cache[ $key ];
		}

		$prefix = 'atmosphere-' . \wp_generate_uuid4() . ':';

		$keep_block_delimiters = static function ( $html, $block ) use ( $prefix ) {
			if ( empty( $block['blockName'] ) ) {
				return $html;
			}

			if ( '' === \trim( (string) $html ) ) {
				return '';
			}

			$name  = \strip_core_block_namespace( $block['blockName'] );
			$attrs = empty( $block['attrs'] ) ? '' : \serialize_block_attributes( $block['attrs'] ) . ' ';

			return \sprintf( '<!-- %1$s%2$s %3$s-->%4$s<!-- /%1$s%2$s -->', $prefix, $name, $attrs, $html );
		};

		\add_filter( 'render_block', $keep_block_delimiters, PHP_INT_MAX, 2 );

		// Removed in `finally`, so the filter can't wrap later renders when a caller catches an exception.
		try {
			$html = $this->render_as_visitor( $post );
		} finally {
			\remove_filter( 'render_block', $keep_block_delimiters, PHP_INT_MAX );
		}

		$html = (string) \preg_replace( '#<!--(\s+/?)wp:#', '<!--$1untrusted-wp:', $html );
		$html = \str_replace( array( '<!-- ' . $prefix, '<!-- /' . $prefix ), array( '<!-- wp:', '<!-- /wp:' ), $html );

		self::$block_cache[ $key ] = \parse_blocks( \trim( $html ) );

		return self::$block_cache[ $key ];
	}

	/**
	 * Whether the post carries real (named) Gutenberg blocks.
	 *
	 * Classic-editor content parses as a single nameless block, so the
	 * presence of at least one named block is the signal that block-tree
	 * parsers can work with the post.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return bool
	 */
	final protected function has_blocks( \WP_Post $post ): bool {
		// Classic content has no blocks to render, so skip the render.
		if ( ! \has_blocks( get_publishable_content( $post ) ) ) {
			return false;
		}

		foreach ( $this->get_blocks( $post ) as $block ) {
			if ( ! empty( $block['blockName'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Rendered post HTML with the_content applied.
	 *
	 * Runs inside setup_postdata()/reset so shortcodes and blocks that
	 * rely on the global post resolve, matching front-end output.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return string
	 */
	final protected function get_rendered_html( \WP_Post $post ): string {
		$key = publishable_content_cache_key( $post );

		if ( isset( self::$rendered_html_cache[ $key ] ) ) {
			return self::$rendered_html_cache[ $key ];
		}

		self::$rendered_html_cache[ $key ] = \trim( $this->render_as_visitor( $post ) );

		return self::$rendered_html_cache[ $key ];
	}

	/**
	 * Render the publishable content as a logged-out visitor sees it.
	 *
	 * Sets up the loop context for the post, renders through
	 * {@see render_publishable_content()}, and restores the previous context.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return string
	 */
	private function render_as_visitor( \WP_Post $post ): string {
		global $wp_query;

		/*
		 * setup_postdata() works through the global $wp_query, which can
		 * be absent in cron / WP-CLI publish paths. Only set up and
		 * restore the loop context when a real query exists; otherwise
		 * run the filter directly so those paths don't fatal.
		 */
		$has_query            = $wp_query instanceof \WP_Query;
		$previous_query_post  = $has_query ? $wp_query->post : null;
		$previous_global_post = $GLOBALS['post'] ?? null;

		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- setup_postdata() does not update the global post.

		if ( $has_query ) {
			$wp_query->post = $post;
			\setup_postdata( $post );
		}

		try {
			$html = render_publishable_content( $post );
		} finally {
			if ( $has_query ) {
				if ( $previous_query_post instanceof \WP_Post ) {
					$GLOBALS['post'] = $previous_query_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the previous loop context.
					$wp_query->post  = $previous_query_post;
					\setup_postdata( $previous_query_post );
				} else {
					\wp_reset_postdata();
				}
			}

			if ( $previous_global_post instanceof \WP_Post ) {
				$GLOBALS['post'] = $previous_global_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the previous global post.
			} else {
				unset( $GLOBALS['post'] );
			}
		}

		return $html;
	}

	/**
	 * Post content rendered to plain text.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return string
	 */
	final protected function get_plain_text( \WP_Post $post ): string {
		return sanitize_text( $this->get_rendered_html( $post ) );
	}

	/**
	 * Collect image attachment IDs referenced by `core/image` blocks.
	 *
	 * Walks the block tree (including inner blocks) and returns the
	 * deduplicated attachment IDs in document order. Blocks without a
	 * resolvable attachment ID (e.g. external-URL images) are skipped.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return int[]
	 */
	final protected function collect_image_attachments( \WP_Post $post ): array {
		$ids = array();

		$this->walk_blocks(
			$this->get_blocks( $post ),
			static function ( array $block ) use ( &$ids ): void {
				if ( 'core/image' === ( $block['blockName'] ?? '' )
					&& ! empty( $block['attrs']['id'] )
				) {
					$ids[] = (int) $block['attrs']['id'];
				}
			}
		);

		return \array_values( \array_unique( $ids ) );
	}

	/**
	 * Build a lexicon image blob ref for an attachment, uploading once.
	 *
	 * Delegates to Post::upload_image_blob(), which caches the blob ref
	 * in post meta so repeated calls (and re-publishes) don't re-upload.
	 *
	 * @param int $attachment_id WordPress attachment ID.
	 * @return array|null Blob reference, or null when the upload fails.
	 */
	final protected function build_image_ref( int $attachment_id ): ?array {
		return Post::upload_image_blob( $attachment_id );
	}

	/**
	 * Clamp text to a lexicon grapheme limit.
	 *
	 * @param string $text          Text to clamp.
	 * @param int    $max_graphemes Maximum graphemes.
	 * @return string
	 */
	final protected function truncate_graphemes( string $text, int $max_graphemes ): string {
		return truncate_graphemes( $text, $max_graphemes );
	}

	/**
	 * WordPress locale as a BCP-47 language tag array.
	 *
	 * @return string[]
	 */
	final protected function get_langs(): array {
		return array( \substr( \get_locale(), 0, 2 ) );
	}

	/**
	 * Convert a GMT datetime string to ISO 8601.
	 *
	 * @param string $datetime GMT datetime.
	 * @return string
	 */
	final protected function iso8601( string $datetime ): string {
		return to_iso8601( $datetime );
	}

	/**
	 * Depth-first walk over a block tree, invoking $visitor per block.
	 *
	 * @param array    $blocks  Parsed blocks.
	 * @param callable $visitor Receives each block array.
	 * @return void
	 */
	final protected function walk_blocks( array $blocks, callable $visitor ): void {
		foreach ( $blocks as $block ) {
			$visitor( $block );

			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->walk_blocks( $block['innerBlocks'], $visitor );
			}
		}
	}

	/**
	 * Plain text of a block.
	 *
	 * Blocks whose text lives in inner blocks (e.g. `core/quote`, which
	 * wraps `core/paragraph`) are gathered recursively; leaf blocks use
	 * their inner HTML. Markup is stripped and entities decoded —
	 * structured formats that carry a `plaintext` field (Leaflet, pckt)
	 * drop inline formatting until facets are supported.
	 *
	 * @param array $block Parsed block.
	 * @return string
	 */
	final protected function block_plaintext( array $block ): string {
		if ( ! empty( $block['innerBlocks'] ) ) {
			$parts = array();
			foreach ( $block['innerBlocks'] as $inner ) {
				$text = $this->block_plaintext( $inner );
				if ( '' !== $text ) {
					$parts[] = $text;
				}
			}

			return \implode( "\n", $parts );
		}

		$text = \wp_strip_all_tags( $block['innerHTML'] ?? '' );
		$text = \html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );

		return \trim( $text );
	}

	/**
	 * Heading level for a `core/heading` block, clamped to 1–6.
	 *
	 * @param array $block Parsed block.
	 * @return int
	 */
	final protected function heading_level( array $block ): int {
		$level = (int) ( $block['attrs']['level'] ?? 2 );

		return \max( 1, \min( 6, $level ) );
	}

	/**
	 * Whether a `core/list` block is ordered.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	final protected function is_ordered_list( array $block ): bool {
		return ! empty( $block['attrs']['ordered'] );
	}

	/**
	 * Plain-text list items for a `core/list` block.
	 *
	 * Each `core/list-item` inner block becomes one entry. Nested lists
	 * are flattened away (their items are dropped) — the core-block tier
	 * intentionally keeps lists single-level. Empty items are skipped.
	 *
	 * @param array $block Parsed list block.
	 * @return string[]
	 */
	final protected function list_item_texts( array $block ): array {
		$items = array();

		foreach ( $block['innerBlocks'] ?? array() as $inner ) {
			if ( 'core/list-item' !== ( $inner['blockName'] ?? '' ) ) {
				continue;
			}

			$text = $this->block_plaintext( $inner );
			if ( '' !== $text ) {
				$items[] = $text;
			}
		}

		return $items;
	}

	/**
	 * Attachment ID referenced by a `core/image` block, if any.
	 *
	 * @param array $block Parsed block.
	 * @return int|null
	 */
	final protected function image_attachment_id( array $block ): ?int {
		$id = (int) ( $block['attrs']['id'] ?? 0 );

		return $id > 0 ? $id : null;
	}

	/**
	 * Alt text for an attachment image.
	 *
	 * With a post, prefers the alt text set on the image block, which
	 * WordPress does not copy back to the attachment. It is read from the
	 * post as a logged-out visitor sees it (see
	 * {@see image_alts_from_rendered_html()}). Falls back to the Media
	 * Library alt text (`_wp_attachment_image_alt`).
	 *
	 * @param int           $attachment_id Attachment ID.
	 * @param \WP_Post|null $post          Optional. Post the image appears in.
	 * @return string
	 */
	final protected function image_alt_text( int $attachment_id, ?\WP_Post $post = null ): string {
		if ( null !== $post ) {
			$block_alts = $this->block_image_alts( $post );

			if ( isset( $block_alts[ $attachment_id ] ) ) {
				return $block_alts[ $attachment_id ];
			}
		}

		$alt = \get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

		return \is_string( $alt ) ? $alt : '';
	}

	/**
	 * Block alt text of the post's images, keyed by attachment ID.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return array<int, string>
	 */
	private function block_image_alts( \WP_Post $post ): array {
		$key = publishable_content_cache_key( $post );

		if ( ! isset( self::$image_alts_cache[ $key ] ) ) {
			self::$image_alts_cache[ $key ] = image_alts_from_rendered_html(
				$this->get_rendered_html( $post ),
				$this->collect_image_attachments( $post )
			);
		}

		return self::$image_alts_cache[ $key ];
	}

	/**
	 * Integer {width,height} aspect ratio for an attachment, or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{width:int,height:int}|null
	 */
	final protected function image_aspect_ratio( int $attachment_id ): ?array {
		return Post::get_attachment_aspect_ratio( $attachment_id );
	}

	/**
	 * Whether saved block/classic content is still present after rendering.
	 *
	 * The block tree from {@see self::get_blocks()} is rendered, but its
	 * attributes are the saved ones, and classic content has no tree. Use
	 * this as an applies_to() guard so a parser falls back to rendered HTML
	 * when, for example, an image a plugin replaced still has its attachment
	 * ID, or classic content was changed by a render-time filter.
	 *
	 * @param \WP_Post $post The WordPress post object.
	 * @return bool
	 */
	final protected function saved_content_survives_rendering( \WP_Post $post ): bool {
		$rendered_html = $this->get_rendered_html( $post );

		if ( '' === \trim( $rendered_html ) ) {
			return false;
		}

		$rendered_text = self::normalize_visibility_text( \wp_strip_all_tags( $rendered_html ) );

		if ( ! $this->has_blocks( $post ) ) {
			$saved_text = self::normalize_visibility_text( \wp_strip_all_tags( get_publishable_content( $post ) ) );

			return '' === $saved_text || \str_contains( $rendered_text, $saved_text );
		}

		$visible = true;

		$this->walk_blocks(
			$this->get_blocks( $post ),
			function ( array $block ) use ( &$visible, $rendered_html, $rendered_text ): void {
				if ( ! $visible ) {
					return;
				}

				$name = (string) ( $block['blockName'] ?? '' );

				if ( 'core/image' === $name ) {
					$attachment_id = $this->image_attachment_id( $block );
					if ( null !== $attachment_id && ! rendered_html_contains_image( $rendered_html, $attachment_id ) ) {
						$visible = false;
					}
					return;
				}

				if ( ! \in_array(
					$name,
					array(
						'',
						'core/paragraph',
						'core/heading',
						'core/list-item',
						'core/quote',
						'core/pullquote',
						'core/code',
						'core/preformatted',
					),
					true
				) ) {
					return;
				}

				$text = self::normalize_visibility_text( $this->block_plaintext( $block ) );
				if ( '' !== $text && ! \str_contains( $rendered_text, $text ) ) {
					$visible = false;
				}
			}
		);

		return $visible;
	}

	/**
	 * Normalize text before comparing saved content with rendered output.
	 *
	 * @param string $text Text to normalize.
	 * @return string
	 */
	private static function normalize_visibility_text( string $text ): string {
		$text      = \html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$collapsed = \preg_replace( '/\s+/u', ' ', $text );

		/*
		 * preg_replace returns null on a PCRE error (e.g. invalid UTF-8
		 * under the /u flag). Keep the pre-collapse text rather than
		 * blanking it, which would skew the saved-content comparison.
		 */
		return \trim( null === $collapsed ? $text : $collapsed );
	}
}
