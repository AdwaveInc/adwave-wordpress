# Adwave for WordPress and WooCommerce

A WordPress plugin that adds the [Adwave](https://adwave.com) tag to your site. With WooCommerce, it also reports each paid order once and each refund, so you can see which ads bring in sales.

## Install

1. Download [`adwave.zip`](https://github.com/AdwaveInc/adwave-wordpress/releases/latest/download/adwave.zip).
2. In WordPress, open **Plugins**, **Add New Plugin**, **Upload Plugin**. Choose the file, install it and activate it.
3. In Adwave, open **Tracking**, choose **WordPress**, then **Set up the plugin**, and copy your setup code.
4. In WordPress, open **Settings**, then **Adwave**. Paste the code and save.

Full guide: https://waverunner.adwave.com/docs/tracking/wordpress

## What it sends

Nothing until you save a setup code. After that:

- Every page loads the Adwave tag.
- When an order reaches Processing or Completed, the plugin sends its number, total, currency, payment time, billing email, and the visitor and click ids from the tag's cookies. If the shopper declined tracking or their browser sends Global Privacy Control, the email is left out.
- When an order is refunded, it sends the order number, amount, currency and time.

Orders are sent in the background with WooCommerce's Action Scheduler. If Adwave can't be reached, the plugin tries again for about 30 days, then leaves a note on the order.

## Checks

`scripts/check.sh` runs the tests in a real WordPress with WooCommerce, then WordPress.org's Plugin Check. It needs Docker.

`scripts/build.sh` writes `dist/adwave.zip`.

## License

GPL-2.0-or-later. See `LICENSE`.
