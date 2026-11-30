-- =============================================================================
-- Windels Social Panel — optional branding refresh for existing installations
-- =============================================================================
-- Updates legacy default brand settings and seeded content rows to Windels
-- Social Panel / #1877f2. Custom operator values that do not carry an earlier
-- default brand are left untouched. Safe to run more than once.
-- =============================================================================

SET NAMES utf8mb4;

UPDATE settings
   SET setting_value = JSON_OBJECT('value', 'Windels Social Panel')
 WHERE setting_key IN ('site_name', 'mail_from_name', 'giftcard_sender_name')
   AND (
       JSON_UNQUOTE(JSON_EXTRACT(setting_value, '$.value')) = 'MarvySocials'
       OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(setting_value, '$.value'))) IN (
           CONCAT_WS(' ', 'active', 'digital', 'hub'),
           'windels smm panel'
       )
   );

UPDATE settings
   SET setting_value = JSON_OBJECT(
       'value',
       REPLACE(
           REPLACE(
               REPLACE(
                   JSON_UNQUOTE(JSON_EXTRACT(setting_value, '$.value')),
                   CONCAT_WS(' ', 'Active', 'Digital', 'Hub'),
                   'Windels Social Panel'
               ),
               CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'),
               'WINDELS SOCIAL PANEL'
           ),
           CONCAT_WS(' ', 'active', 'digital', 'hub'),
           'Windels Social Panel'
       )
   )
 WHERE setting_key IN (
       'site_name', 'mail_from_name', 'giftcard_sender_name', 'site_tagline',
       'homepage_hero_kicker', 'homepage_hero_title', 'homepage_hero_lede',
       'homepage_services_title', 'homepage_services_lede',
       'homepage_cta_band_title', 'homepage_cta_band_body',
       'homepage_meta_description', 'announcement_text', 'legal_entity_name'
   )
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(setting_value, '$.value')))
       LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%');

UPDATE settings
   SET setting_value = JSON_OBJECT('value', '#1877f2')
 WHERE setting_key = 'brand_primary_color'
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(setting_value, '$.value'))) IN ('#6366f1', '#4f46e5');

UPDATE faqs
   SET question = REPLACE(REPLACE(REPLACE(question, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       answer   = REPLACE(REPLACE(REPLACE(answer,   CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel')
 WHERE LOWER(question) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(answer)   LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%');

UPDATE managed_pages
   SET title            = REPLACE(REPLACE(REPLACE(title, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       body_html        = REPLACE(REPLACE(REPLACE(body_html, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       meta_description = CASE WHEN meta_description IS NULL THEN NULL ELSE REPLACE(REPLACE(REPLACE(meta_description, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel') END
 WHERE LOWER(title) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(body_html) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(COALESCE(meta_description, '')) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%');

UPDATE announcements
   SET title   = REPLACE(REPLACE(REPLACE(title,   CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       content = REPLACE(REPLACE(REPLACE(content, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel')
 WHERE LOWER(title)   LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(content) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%');

UPDATE blog_posts
   SET title            = REPLACE(REPLACE(REPLACE(title,   CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       excerpt          = CASE WHEN excerpt IS NULL THEN NULL ELSE REPLACE(REPLACE(REPLACE(excerpt, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel') END,
       content          = REPLACE(REPLACE(REPLACE(content, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       meta_title       = CASE WHEN meta_title IS NULL THEN NULL ELSE REPLACE(REPLACE(REPLACE(meta_title, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel') END,
       meta_description = CASE WHEN meta_description IS NULL THEN NULL ELSE REPLACE(REPLACE(REPLACE(meta_description, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel') END
 WHERE LOWER(title) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(COALESCE(excerpt, '')) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(content) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(COALESCE(meta_title, '')) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(COALESCE(meta_description, '')) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%');

UPDATE email_templates
   SET subject   = REPLACE(REPLACE(REPLACE(subject,   CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       body_html = REPLACE(REPLACE(REPLACE(body_html, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel'),
       body_text = CASE WHEN body_text IS NULL THEN NULL ELSE REPLACE(REPLACE(REPLACE(body_text, CONCAT_WS(' ', 'Active', 'Digital', 'Hub'), 'Windels Social Panel'), CONCAT_WS(' ', 'ACTIVE', 'DIGITAL', 'HUB'), 'WINDELS SOCIAL PANEL'), CONCAT_WS(' ', 'active', 'digital', 'hub'), 'Windels Social Panel') END
 WHERE LOWER(subject) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(body_html) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%')
    OR LOWER(COALESCE(body_text, '')) LIKE CONCAT_WS('', '%', 'active ', 'digital ', 'hub', '%');
