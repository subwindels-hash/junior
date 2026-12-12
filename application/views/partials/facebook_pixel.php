<?php defined('BASEPATH') OR exit('No direct script access allowed');
/**
 * Facebook/Meta Pixel base code + optional event dispatch.
 * Renders nothing when no pixel ID is configured.
 *
 * Event sources (head position only):
 *  - flashdata('pixel_event') JSON: {"event":"Purchase","params":{...}} (one-shot)
 *  - $pixel_event  (single event array, passed by the view/layout)
 *  - $pixel_events (array of event arrays)
 */
$pixel_id = function_exists('marvy_facebook_pixel_id') ? marvy_facebook_pixel_id() : '';
$position = isset($position) ? $position : 'head';

// Collect/consume queued events (head only). Consume flashdata even when the
// pixel is disabled so it never lingers in the session.
$__pixel_events = array();
if ($position !== 'noscript') {
    try {
        if (isset($this->session) && is_object($this->session) && method_exists($this->session, 'flashdata')) {
            $__flash = $this->session->flashdata('pixel_event');
            if (is_string($__flash) && $__flash !== '') {
                $__d = json_decode($__flash, true);
                if (is_array($__d) && !empty($__d['event']) && $pixel_id !== '') {
                    $__pixel_events[] = $__d;
                }
            }
        }
    } catch (Throwable $e) { /* tracking must never break a page */ }
    if ($pixel_id !== '') {
        if (!empty($pixel_event) && is_array($pixel_event) && !empty($pixel_event['event'])) {
            $__pixel_events[] = $pixel_event;
        }
        if (!empty($pixel_events) && is_array($pixel_events)) {
            foreach ($pixel_events as $__pe) {
                if (is_array($__pe) && !empty($__pe['event'])) $__pixel_events[] = $__pe;
            }
        }
    }
}

if ($pixel_id === '') return;
if ($position === 'noscript'): ?>
<noscript><img height="1" width="1" style="display:none" alt="" src="https://www.facebook.com/tr?id=<?=htmlspecialchars($pixel_id, ENT_QUOTES, 'UTF-8')?>&amp;ev=PageView&amp;noscript=1"></noscript>
<?php return; endif; ?>
<!-- Meta Pixel Code -->
<script <?=csp_nonce_attr()?>>
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init', <?=json_encode($pixel_id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>);
fbq('track', 'PageView');
window.marvyPixelTrack = function(event, params){ if(typeof fbq==='function'){ try{ fbq('track', event, params||{}); }catch(e){} } };
<?php foreach ($__pixel_events as $__pe):
    $__ename = preg_replace('/[^A-Za-z0-9_]/', '', (string)$__pe['event']);
    if ($__ename === '') continue;
    $__params = (isset($__pe['params']) && is_array($__pe['params'])) ? $__pe['params'] : new stdClass();
?>
fbq('track', <?=json_encode($__ename, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>, <?=json_encode($__params, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>);
<?php endforeach; ?>
</script>
<!-- End Meta Pixel Code -->
