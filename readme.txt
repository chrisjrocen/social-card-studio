=== Social Card Studio ===
Contributors: ocenchris
Tags: open graph, social media, og image, twitter card, seo
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Draws a branded share image for every post, from its title, author and photo. Works with your SEO plugin.

== Description ==

When someone shares your post on Facebook, X, LinkedIn, WhatsApp or Slack, the preview shows one image. Usually that is the featured image, cropped badly and with nothing to say what the post is about.

Social Card Studio draws a proper 1200 × 630 image for each post, with its headline, author, category and featured image in your brand colour. It does this in the background when you publish, on your own server.

= What it does =

* **Six designs**, from a photo with a headline to a plain statement in your brand colour. Preview them with your own posts before you choose.
* **Automatic.** Cards are drawn when you publish and redrawn when the title, author, category or featured image changes.
* **Covers your old posts.** Draw cards for the whole archive in one go, or let each be drawn the first time a network asks for it.
* **A panel in the editor** to change the headline, design or alt text of one card, or switch it off.
* **A card for your homepage** and any page without one of its own.
* **Alt text** on every image.
* **Posts and any public post type.**

= Works with your SEO plugin =

Yoast SEO, Rank Math, SEOPress, All in One SEO, The SEO Framework and Slim SEO keep printing the tags and are given the card as the image. An image you picked by hand in the SEO plugin is left alone.

Without one of these, the plugin prints the Open Graph and X tags itself.

= For developers =

* WP-CLI: `wp scstudio generate`, `regenerate`, `doctor`, `purge` and `test-render`.
* Multisite: set defaults for the network, and lock them if you wish.
* [Filters and actions](https://github.com/chrisjrocen/social-card-studio/blob/main/docs/hooks.md) for the text, designs, fonts and storage.

= Languages and alphabets =

The included fonts cover the Latin, Cyrillic and Greek alphabets, with the letters of languages such as Luganda, Yoruba, Polish and Vietnamese. A title in another alphabet, such as Arabic, Amharic or Chinese, is not drawn. That post is shared with its featured image or your site card instead. Developers can supply a font for alphabets that do not join or reorder letters.

Accents that exist only as a separate mark, such as the tones over ọ and ẹ in Yoruba, are left out of the image.

== Installation ==

1. In your dashboard, open **Plugins > Add New Plugin** and search for "Social Card Studio".
2. Install and activate it.
3. Open **Social Cards > Design**, then choose a design and your brand colour.
4. To cover posts you have already published, open **Social Cards > Bulk generate**.

Your server needs PHP's GD extension with FreeType support. Most hosts have it, and the plugin tells you if yours does not.

== Frequently Asked Questions ==

= My post still shows the old image when I share it. Why? =

Social networks keep a copy of the preview. Ask for a fresh one with Facebook's Sharing Debugger or LinkedIn's Post Inspector.

= Does it change my featured image? =

No. The card is a separate file, and is only used in the tags that social networks read.

= Where are the images stored? =

In `wp-content/uploads/social-card-studio`. They do not appear in the Media Library.

= Does it slow down my site? =

Cards are drawn in the background, not while a visitor loads a page. A visitor's page only gains a few lines in its head.

= Can I use my theme's font? =

Yes, if the theme includes it as a TTF or OTF file. Most themes ship WOFF2, which PHP cannot draw with, so the closest included font is used. **Social Cards > Diagnostics** shows which font was chosen and why.

= What happens to my cards if I delete the plugin? =

They stay, unless you turn on "Delete all cards and settings when the plugin is deleted" in the settings first.

== Screenshots ==

1. Choose a design and preview it with your own posts.
2. The panel in the editor, with the finished card.
3. See which posts have a card in the post list.
4. Draw cards for posts you have already published.
5. Settings.

== External services ==

The plugin draws every card on your own server. It contacts one outside service, and only if you turn it on.

**Gravatar** provides author profile pictures. If you tick "Download author pictures from Gravatar" under Social Cards > Settings, and use a design that shows the author's picture, your server requests that picture from gravatar.com when it draws a card. The request contains a hash of the author's email address and your server's IP address. The picture is kept on your server for 30 days. No visitor data is sent. This is off by default.

Gravatar is run by Automattic: [terms of service](https://wordpress.com/tos/), [privacy policy](https://automattic.com/privacy/).

== Source code ==

The plugin is developed at [github.com/chrisjrocen/social-card-studio](https://github.com/chrisjrocen/social-card-studio). `build/index.js` is compiled from the files in [editor/src](https://github.com/chrisjrocen/social-card-studio/tree/main/editor/src). To build it, run `npm ci` and `npm run build` in the `editor` folder.

It includes [Action Scheduler](https://actionscheduler.org/) (GPLv3 or later) and the fonts Inter, Source Serif 4 and JetBrains Mono (SIL Open Font License 1.1).

== Changelog ==

= 1.0.0 =
* First release.
