==============================================================================
  Landing A/B Test — WordPress.org directory graphic assets
==============================================================================

This folder holds the icon, banner, and screenshot files that WordPress.org
displays on the plugin's directory listing page. The files are NOT bundled
inside the plugin ZIP — they live in a separate `/assets/` path on
WordPress.org SVN. The `.wordpress-org/` naming convention here matches what
tools like GitHub Actions `10up/action-wordpress-plugin-deploy` expect.

------------------------------------------------------------------------------
  REQUIRED FILES (add before you submit)
------------------------------------------------------------------------------

Icons (shown next to the plugin name in search results + install screens):

    icon-128x128.png           128 x 128 px     (minimum)
    icon-256x256.png           256 x 256 px     (retina)

Banners (shown as a hero image on the plugin's listing page):

    banner-772x250.png         772 x 250 px     (standard)
    banner-1544x500.png       1544 x 500 px     (retina)

Screenshots (correspond 1:1 to the "== Screenshots ==" entries in readme.txt):

    screenshot-1.png           ~1200 px wide recommended
    screenshot-2.png
    screenshot-3.png
    screenshot-4.png

The currently-documented screenshot list in readme.txt is:

    1. Settings page — Original + Method, side-by-side Variant A/B cards
       with page preview chips.
    2. Searchable country picker with chip-style selection.
    3. Analytics page — visits, conversions, conversion rate per variant,
       with 7/30/all-time filter and CSV export.
    4. Admin tools — reset my cookies, preview-as-variant, preview-as-country.

Add or remove screenshot-N.png files to match the final readme list.

------------------------------------------------------------------------------
  FILE FORMAT NOTES
------------------------------------------------------------------------------

- PNG or JPG. PNG strongly preferred for the icon (transparency).
- No GIF or SVG — WP.org doesn't render them in the listing UI.
- Aim for under 500 KB per file so the plugin page loads quickly.
- Do NOT include "Powered by WordPress" or any upgrade-prompt imagery
  (WP directory guideline #10 / #11).

------------------------------------------------------------------------------
  HOW THESE REACH WORDPRESS.ORG
------------------------------------------------------------------------------

Two options:

1. Manual SVN:
     svn checkout https://plugins.svn.wordpress.org/landing-ab-test
     copy all files from this folder into the /assets/ path
     svn add * ; svn commit -m "Add plugin graphic assets"

2. GitHub → WP.org deploy action (recommended):
     Use 10up/action-wordpress-plugin-deploy. It reads from
     `.wordpress-org/` automatically and pushes the files to the SVN
     `/assets/` path on each release.
