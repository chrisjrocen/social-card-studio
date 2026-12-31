# Hooks

Every filter and action Social Card Studio offers to themes and other plugins. All of them
start with `scstudio_`. Put the examples in a small plugin or in your theme's
`functions.php`.

- [Changing what a card says and looks like](#changing-what-a-card-says-and-looks-like)
- [Fonts and languages](#fonts-and-languages)
- [Deciding which posts get a card](#deciding-which-posts-get-a-card)
- [Tags and fallbacks](#tags-and-fallbacks)
- [Storage and CDNs](#storage-and-cdns)
- [Limits and housekeeping](#limits-and-housekeeping)

A card is only redrawn when something it is known to depend on changes. A filter is not one
of those things, so after adding or changing one, redraw existing cards with
**Social Cards → Bulk generate**, or `wp scstudio regenerate --all`.

## Changing what a card says and looks like

### `scstudio_resolve_token` (filter)

The values templates can print, as strings. Use it to print a custom field.

| Parameter | Type | |
|---|---|---|
| `$tokens` | `array<string, string>` | Values by token name. |
| `$post_id` | `int` | 0 for the site card. |

```php
add_filter( 'scstudio_resolve_token', function ( $tokens, $post_id ) {
	if ( 'product' === get_post_type( $post_id ) ) {
		$tokens['subhead'] = (string) get_post_meta( $post_id, 'tagline', true );
	}

	return $tokens;
}, 10, 2 );
```

### `scstudio_card_document` (filter)

The Card Document, as an array, just before it is drawn. The result is validated. An invalid
one is reported with `_doing_it_wrong()` and ignored, so the card is still drawn.

| Parameter | Type | |
|---|---|---|
| `$document` | `array` | See the JSON files in `src/Templates/presets`. |
| `$post_id` | `int` | 0 for the site card. |
| `$language` | `string` | Locale of the card, such as `fr_FR`. |

```php
// Hide the author on sponsored posts.
add_filter( 'scstudio_card_document', function ( $document, $post_id ) {
	if ( has_tag( 'sponsored', $post_id ) ) {
		$document['layers'] = array_values( array_filter(
			$document['layers'],
			fn ( $layer ) => 'author' !== $layer['id']
		) );
	}

	return $document;
}, 10, 2 );
```

### `scstudio_template_registry` (filter)

The available templates, by ID. Add your own Card Document to offer it on the Design screen.
Documents that fail validation are left out.

```php
add_filter( 'scstudio_template_registry', function ( $templates ) {
	$json = file_get_contents( get_theme_file_path( 'cards/magazine.json' ) );

	$templates['magazine'] = json_decode( $json, true );

	return $templates;
} );
```

### `scstudio_card_alt_text` (filter)

The generated alt text. Not applied to alt text an author wrote.

| Parameter | Type | |
|---|---|---|
| `$alt` | `string` | |
| `$tokens` | `array<string, string>` | |

```php
add_filter( 'scstudio_card_alt_text', fn ( $alt ) => 'Share image: ' . $alt );
```

### `scstudio_renderers` (filter)

The drawing engines, as objects implementing `ChrxDigital\SocialCardStudio\Render\Renderer`.
The supported engine with the highest priority is used.

```php
add_filter( 'scstudio_renderers', function ( $renderers ) {
	$renderers[] = new My_Renderer();

	return $renderers;
} );
```

## Fonts and languages

### `scstudio_font_paths` (filter)

Font files to try before the plugin's own choice. The first readable TTF, OTF or TTC file
wins. Unusable paths are skipped and listed under Diagnostics.

| Parameter | Type | |
|---|---|---|
| `$paths` | `string[]` | Absolute paths. |
| `$role` | `string` | `heading`, `body` or `mono`. |
| `$weight` | `int` | 100 to 900. |

```php
add_filter( 'scstudio_font_paths', function ( $paths, $role, $weight ) {
	if ( 'heading' === $role ) {
		$paths[] = get_theme_file_path( 'fonts/Brand-Bold.ttf' );
	}

	return $paths;
}, 10, 3 );
```

### `scstudio_script_fallback_font` (filter)

The font for text no other font covers. The bundled fonts cover Latin alphabets only, so
this is how to support Cyrillic, Greek, Amharic, Chinese and others. The font must contain
every character of the text, including any Latin in it.

| Parameter | Type | |
|---|---|---|
| `$substitute` | `ResolvedFont\|null` | |
| `$script` | `string` | `cyrillic`, `greek`, `ethiopic`, `han`, `kana`, `hangul`, `hebrew` and so on. |
| `$font` | `ResolvedFont` | The font that lacks the characters. |

```php
use ChrxDigital\SocialCardStudio\Render\ResolvedFont;

add_filter( 'scstudio_script_fallback_font', function ( $substitute, $script, $font ) {
	if ( 'ethiopic' !== $script ) {
		return $substitute;
	}

	return new ResolvedFont(
		$font->role,
		'Noto Sans Ethiopic',
		get_theme_file_path( 'fonts/NotoSansEthiopic-Bold.ttf' ),
		$font->weight
	);
}, 10, 3 );
```

### `scstudio_can_shape_complex_scripts` (filter)

Whether the engine can shape Arabic, Devanagari and Thai. `false` by default, because GD
cannot. Return `true` only together with a renderer that can.

### `scstudio_card_language` (filter)

The locale a card is drawn in, which decides how its date and reading time are written.
Polylang and WPML are detected without help.

| Parameter | Type | |
|---|---|---|
| `$locale` | `string` | |
| `$post_id` | `int` | 0 for the site card. |

```php
add_filter( 'scstudio_card_language', function ( $locale, $post_id ) {
	return has_category( 'francais', $post_id ) ? 'fr_FR' : $locale;
}, 10, 2 );
```

## Deciding which posts get a card

### `scstudio_should_generate` (filter)

Return `false` to refuse to draw a card.

```php
add_filter( 'scstudio_should_generate', function ( $generate, $post ) {
	return $generate && ! has_tag( 'internal', $post );
}, 10, 2 );
```

### `scstudio_priority_for_post` (filter)

Whether the card is used rather than the SEO plugin's image. By default an image someone
picked by hand wins.

| Parameter | Type | |
|---|---|---|
| `$use_card` | `bool` | |
| `$post_id` | `int` | |
| `$has_manual` | `bool` | Whether an image was picked by hand. |

```php
// Always use the card on press releases.
add_filter( 'scstudio_priority_for_post', function ( $use_card, $post_id ) {
	return 'press_release' === get_post_type( $post_id ) ? true : $use_card;
}, 10, 2 );
```

## Tags and fallbacks

### `scstudio_output_own_tags` (filter)

Return `false` when your theme prints its own `og:` and `twitter:` tags. With a supported
SEO plugin active the plugin prints none anyway.

```php
add_filter( 'scstudio_output_own_tags', '__return_false' );
```

### `scstudio_fallback_chain` (filter)

The steps tried in turn to find an image, as callables taking a post ID and returning a
`ResolvedImage` or `null`. The order is: current card, outdated card, the SEO plugin's
manual image, featured image, site card, site logo.

```php
use ChrxDigital\SocialCardStudio\Delivery\ResolvedImage;

add_filter( 'scstudio_fallback_chain', function ( $chain ) {
	$chain[] = fn ( $post_id ) => new ResolvedImage( 'https://example.com/share.jpg', 1200, 630 );

	return $chain;
} );
```

### `scstudio_serve_stale` (filter)

Whether an outdated card is used until its replacement is drawn. `true` by default.

## Storage and CDNs

### `scstudio_card_dir` and `scstudio_card_url` (filters)

The directory cards are stored in, and the address it is served from. Change both together.

```php
add_filter( 'scstudio_card_url', fn () => 'https://cdn.example.com/social-cards' );
```

### `scstudio_card_written` (action)

A card file was written. Use it to push the file to a CDN.

| Parameter | Type | |
|---|---|---|
| `$path` | `string` | Absolute path. |
| `$post_id` | `int` | 0 for the site card. |
| `$record` | `CardRecord` | |

```php
add_action( 'scstudio_card_written', function ( $path, $post_id ) {
	my_cdn_upload( $path );
}, 10, 2 );
```

### `scstudio_card_purged` (action)

A replaced card file passed its grace window and was deleted. Receives `$path` and `$post_id`.

## Limits and housekeeping

| Hook | Default | |
|---|---|---|
| `scstudio_grace_days` (filter) | `30` | Days a replaced card stays online, since social networks keep linking to it. |
| `scstudio_event_retention_days` (filter) | `90` | Days events are kept for Diagnostics. |
| `scstudio_backfill_limit` (filter) | `5000` | Most posts one bulk run covers. |
| `scstudio_lazy_timeout` (filter) | `5` | Seconds allowed for drawing a card on request. |
| `scstudio_rate_limits` (filter) | `[ 'limit' => 60, 'window' => 3600 ]` | Requests per address for the on-request endpoint. `limit` 0 turns it off. |
| `scstudio_degrade_below_bytes` (filter) | See `src/Render/MemoryGuard.php` | Free memory under which shadows and large sources are simplified. |
| `scstudio_settings_changed` (action) | | Settings were saved. |
| `scstudio_endpoint_finished` (action) | | A request to the on-request endpoint is about to end. Made for tests. |

```php
add_filter( 'scstudio_grace_days', fn () => 90 );
```
