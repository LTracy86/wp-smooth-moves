# Seed to Stage - WP Smooth Moves Table Migration Reference

Prepared 2026-07-12 by Lincoln Tracy, Tracy Digital Media LLC.

This documents exactly which database tables move when a staging copy of
seedtostage.com is pushed to live with WP Smooth Moves, and which tables are
held back so live data survives the push. Row counts are from the live-site
snapshot taken 2026-04-22 (the verified staging-to-live transfer audit) and
are included to show which tables carry real data.

## How the split is decided

WP Smooth Moves does not use a per-site configuration. Two fixed rules apply
on every run:

1. **Prefix scope.** Only tables starting with the site's WordPress prefix
   (`wp_` on S2S) are exported at all. Any table without that prefix never
   migrates.
2. **Preserve Data mode.** When the "preserve data" option is enabled on a
   staging-to-live import, a list built into the plugin
   (`wpsm_get_preserve_tables()` in `wp-smooth-moves.php`, v0.0.28) skips
   every table holding transactional data - orders, customers, form entries,
   contact records, logs. Those tables keep their live contents. Everything
   else is overwritten with the staging copy.

Of the 146 tables on the S2S site: **61 are preserved on live** and
**85 migrate from staging**.

The 2026-04-22 transfer was audited table-by-table and passed: all 1,273
orders, 979 customers, 1,490 form entries, and all FunnelKit contact and
conversion data survived, while staging content (products, templates,
funnels, forms) arrived intact. See `audit-report-2026-04-22-verified.md`.

---

## Preserved on live (61 tables)

These keep their live contents during a push. New orders, customers, and
form submissions that happened on live while staging was being worked on
are safe.

### WooCommerce orders, customers, payment tokens (19 tables)

| Table | Rows on live |
|---|---:|
| `wp_wc_customer_lookup` | 979 |
| `wp_wc_download_log` | 143 |
| `wp_wc_order_addresses` | 2,510 |
| `wp_wc_order_coupon_lookup` | 39 |
| `wp_wc_order_operational_data` | 1,273 |
| `wp_wc_order_product_lookup` | 1,460 |
| `wp_wc_order_stats` | 1,274 |
| `wp_wc_order_tax_lookup` | 468 |
| `wp_wc_orders` | 1,273 |
| `wp_wc_orders_meta` | 36,244 |
| `wp_wc_reserved_stock` | 6 |
| `wp_wc_zapier_history` | 978 |
| `wp_woocommerce_downloadable_product_permissions` | 115 |
| `wp_woocommerce_log` | 0 |
| `wp_woocommerce_order_itemmeta` | 22,532 |
| `wp_woocommerce_order_items` | 2,438 |
| `wp_woocommerce_payment_tokenmeta` | 5 |
| `wp_woocommerce_payment_tokens` | 1 |
| `wp_woocommerce_sessions` | 978 |

### FunnelKit contacts, analytics, automation queue (29 tables)

| Table | Rows on live |
|---|---:|
| `wp_bwf_ab_experiments` | 1 |
| `wp_bwf_action_claim` | 0 |
| `wp_bwf_actions` | 8 |
| `wp_bwf_contact` | 1,095 |
| `wp_bwf_contact_fields` | 246 |
| `wp_bwf_contact_meta` | 0 |
| `wp_bwf_conversion_tracking` | 918 |
| `wp_bwf_optin_entries` | 6 |
| `wp_bwf_wc_customers` | 893 |
| `wp_bwfan_abandonedcarts` | 206 |
| `wp_bwfan_automation_complete_contact` | 212 |
| `wp_bwfan_automation_contact` | 3 |
| `wp_bwfan_automation_contact_claim` | 0 |
| `wp_bwfan_automation_contact_trail` | 710 |
| `wp_bwfan_automation_events` | 0 |
| `wp_bwfan_contact_note` | 0 |
| `wp_bwfan_conversions` | 26 |
| `wp_bwfan_engagement_tracking` | 316 |
| `wp_bwfan_engagement_trackingmeta` | 316 |
| `wp_bwfan_link_metrics` | 33 |
| `wp_bwfan_links` | 2 |
| `wp_bwfan_message` | 0 |
| `wp_bwfan_message_unsubscribe` | 8 |
| `wp_wfacp_stats` | 929 |
| `wp_wfco_report_views` | 718 |
| `wp_wfob_stats` | 789 |
| `wp_wfocu_event` | 209 |
| `wp_wfocu_event_meta` | 513 |
| `wp_wfocu_session` | 71 |

### Gravity Forms entries (5 tables)

| Table | Rows on live |
|---|---:|
| `wp_gf_draft_submissions` | 0 |
| `wp_gf_entry` | 1,490 |
| `wp_gf_entry_meta` | 8,483 |
| `wp_gf_entry_notes` | 2,363 |
| `wp_gf_form_view` | 170 |

### Stripe Tax transactions (2 tables)

| Table | Rows on live |
|---|---:|
| `wp_stripe_tax_for_wc_calculate_tax` | 3,142 |
| `wp_stripe_tax_for_wc_tax_transactions` | 849 |

### Smart Coupons logs (2 tables)

| Table | Rows on live |
|---|---:|
| `wp_wcsc_error_logs` | 0 |
| `wp_wcsc_logs` | 860 |

### Action Scheduler queue (4 tables)

| Table | Rows on live |
|---|---:|
| `wp_actionscheduler_actions` | 1,931 |
| `wp_actionscheduler_claims` | 2 |
| `wp_actionscheduler_groups` | 25 |
| `wp_actionscheduler_logs` | 6,040 |

---

## Migrates from staging (85 tables)

These are overwritten with the staging copy. All design, content, product,
and configuration changes made on staging arrive through these.

### WP core content and config (11 tables)

| Table | Rows on live |
|---|---:|
| `wp_commentmeta` | 835 |
| `wp_comments` | 4,360 |
| `wp_links` | 0 |
| `wp_options` | 1,352 |
| `wp_postmeta` | 27,787 |
| `wp_posts` | 3,628 |
| `wp_snippets` | 4 |
| `wp_term_relationships` | 383 |
| `wp_term_taxonomy` | 61 |
| `wp_termmeta` | 80 |
| `wp_terms` | 61 |

### WP users (CAUTION - see notes) (2 tables)

| Table | Rows on live |
|---|---:|
| `wp_usermeta` | 385 |
| `wp_users` | 6 |

### WooCommerce catalog, shipping, tax config (17 tables)

| Table | Rows on live |
|---|---:|
| `wp_wc_admin_note_actions` | 149 |
| `wp_wc_admin_notes` | 118 |
| `wp_wc_category_lookup` | 4 |
| `wp_wc_product_attributes_lookup` | 0 |
| `wp_wc_product_download_directories` | 5 |
| `wp_wc_product_meta_lookup` | 31 |
| `wp_wc_rate_limits` | 0 |
| `wp_wc_tax_rate_classes` | 0 |
| `wp_wc_webhooks` | 2 |
| `wp_woocommerce_api_keys` | 0 |
| `wp_woocommerce_attribute_taxonomies` | 0 |
| `wp_woocommerce_shipping_zone_locations` | 0 |
| `wp_woocommerce_shipping_zone_methods` | 0 |
| `wp_woocommerce_shipping_zones` | 0 |
| `wp_woocommerce_tax_rate_locations` | 0 |
| `wp_woocommerce_tax_rates` | 0 |
| `wp_wt_sc_coupon_lookup` | 5 |

### FunnelKit funnels, automations, templates (config) (15 tables)

| Table | Rows on live |
|---|---:|
| `wp_bwf_funnelmeta` | 8 |
| `wp_bwf_funnels` | 3 |
| `wp_bwf_options` | 4 |
| `wp_bwfan_automation_step` | 6 |
| `wp_bwfan_automationmeta` | 23 |
| `wp_bwfan_automations` | 1 |
| `wp_bwfan_field_groups` | 0 |
| `wp_bwfan_fields` | 10 |
| `wp_bwfan_import_export` | 0 |
| `wp_bwfan_templates` | 5 |
| `wp_bwfan_terms` | 0 |
| `wp_fk_cart` | 14 |
| `wp_fk_cart_products` | 0 |
| `wp_wfco_connectormeta` | 0 |
| `wp_wfco_connectors` | 0 |

### Gravity Forms form definitions (5 tables)

| Table | Rows on live |
|---|---:|
| `wp_gf_addon_feed` | 1 |
| `wp_gf_form` | 1 |
| `wp_gf_form_meta` | 1 |
| `wp_gf_form_revisions` | 0 |
| `wp_gf_rest_api_keys` | 2 |

### Stripe Tax config and product codes (3 tables)

| Table | Rows on live |
|---|---:|
| `wp_stripe_tax_for_wc_options` | 3 |
| `wp_stripe_tax_for_wc_products` | 30 |
| `wp_stripe_tax_for_wc_tax_codes` | 640 |

### SEO (SEOPress, Yoast, Surfer) (9 tables)

| Table | Rows on live |
|---|---:|
| `wp_seopress_content_analysis` | 69 |
| `wp_seopress_seo_issues` | 634 |
| `wp_seopress_significant_keywords` | 756 |
| `wp_surfer_gsc_traffic` | 209 |
| `wp_yoast_indexable` | 0 |
| `wp_yoast_indexable_hierarchy` | 0 |
| `wp_yoast_migrations` | 23 |
| `wp_yoast_primary_term` | 0 |
| `wp_yoast_seo_links` | 0 |

### Performance and media optimization (12 tables)

| Table | Rows on live |
|---|---:|
| `wp_ewwwio_images` | 617 |
| `wp_ewwwio_queue` | 0 |
| `wp_imagify_files` | 1,716 |
| `wp_imagify_folders` | 1 |
| `wp_jetpack_sync_queue` | 1 |
| `wp_wpr_above_the_fold` | 58 |
| `wp_wpr_lazy_render_content` | 58 |
| `wp_wpr_performance_monitoring` | 1 |
| `wp_wpr_preconnect_external_domains` | 58 |
| `wp_wpr_preload_fonts` | 0 |
| `wp_wpr_rocket_cache` | 87 |
| `wp_wpr_rucss_used_css` | 58 |

### ShopMagic (8 tables)

| Table | Rows on live |
|---|---:|
| `wp_shopmagic_automation_outcome` | 0 |
| `wp_shopmagic_automation_outcome_logs` | 0 |
| `wp_shopmagic_guest` | 4 |
| `wp_shopmagic_guest_meta` | 34 |
| `wp_shopmagic_marketing_lists` | 0 |
| `wp_shopmagic_optin_email` | 0 |
| `wp_shopmagic_tracked_emails` | 0 |
| `wp_shopmagic_tracked_emails_clicks` | 0 |

### Misc plugin tables (3 tables)

| Table | Rows on live |
|---|---:|
| `wp_ddp_log` | 7 |
| `wp_ddp_redirects` | 0 |
| `wp_wpfm_backup` | 0 |

---

## Cautions

- **Users migrate from staging.** `wp_users` and `wp_usermeta` are on the
  migrate side - the import overwrites them with staging's copy (the plugin
  only rescues the logged-in admin's own row so the session survives). S2S
  has 6 staff accounts and customers check out as guests, so this is fine
  in practice - but any WP user account created on live after the staging
  clone was taken would be lost. Take a fresh staging clone before a push.
- **Comments migrate from staging.** `wp_comments` (4,360 rows, includes
  WooCommerce order notes stored as comments on legacy setups and product
  reviews) comes from staging. Same rule: fresh clone before push.
- **Payment gateway credentials are handled separately.** Even though
  `wp_options` migrates, the plugin captures six gateway settings from live
  before import and restores them after: Stripe, PayPal, PayPal Payments,
  FunnelKit Stripe, and the Gravity Forms Stripe and PayPal add-on settings.
  Live keys are never replaced by staging test keys.
- **ShopMagic tables are not on the preserve list.** `wp_shopmagic_guest`
  and the tracked-email tables migrate from staging. Counts are near zero
  today; if ShopMagic usage grows, these should be added to the preserve
  list in the plugin.
- **The preserve list is universal, not per-site.** It ships inside the
  plugin so no site can drift because someone forgot to configure
  exclusions. Changing it means updating `wpsm_get_preserve_tables()` and
  releasing a new plugin version.
