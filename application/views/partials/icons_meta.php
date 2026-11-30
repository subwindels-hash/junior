<?php defined('BASEPATH') OR exit('No direct script access allowed');
$icon_site = function_exists('marvy_site_name') ? marvy_site_name() : 'Windels Social Panel';
$icon_short = strtok($icon_site, ' ');
$custom_fav = function_exists('marvy_brand_setting') ? marvy_brand_setting('brand_favicon_url') : null;
?>
<?php if (!empty($custom_fav)): ?>
<link rel="icon" href="<?=htmlspecialchars($custom_fav)?>">
<link rel="apple-touch-icon" href="<?=htmlspecialchars($custom_fav)?>">
<?php else: ?>
<link rel="icon" href="<?=base_url('assets/brand/favicon.svg')?>?v=wsp2" type="image/svg+xml">
<link rel="icon" href="<?=base_url('assets/brand/favicon.ico')?>?v=wsp2" sizes="any">
<link rel="icon" href="<?=base_url('assets/brand/favicon-32.png')?>?v=wsp2" sizes="32x32" type="image/png">
<link rel="icon" href="<?=base_url('assets/brand/favicon-16.png')?>?v=wsp2" sizes="16x16" type="image/png">
<link rel="apple-touch-icon" href="<?=base_url('assets/brand/apple-touch-icon.png')?>?v=wsp2">
<?php endif; ?>
<link rel="manifest" href="<?=base_url('assets/brand/site.webmanifest')?>?v=wsp2">
<meta name="theme-color" content="#1877f2">
<meta name="application-name" content="<?=htmlspecialchars($icon_site)?>">
<meta name="apple-mobile-web-app-title" content="<?=htmlspecialchars($icon_short)?>">
