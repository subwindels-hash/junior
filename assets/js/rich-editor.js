/**
 * Tiny rich-text editor for product descriptions (and any [data-rte] block).
 * No dependencies. Works under strict CSP (no inline handlers).
 *
 * Expects:
 *   [data-rte]              container
 *   [data-rte-editor]       contenteditable area
 *   [data-rte-input]        hidden/visually-hidden textarea to submit
 *   [data-rte-file]         hidden file input
 *   data-upload-url         POST endpoint returning JSON {ok:true,url:"..."}
 * The form's CSRF hidden input is read automatically.
 */
(function () {
  'use strict';

  function closestForm(el) {
    while (el && el.nodeName !== 'FORM') el = el.parentNode;
    return el;
  }

  function csrf(form) {
    // CI3 CSRF field is the hidden input whose name is not in this small set.
    var inputs = form.querySelectorAll('input[type="hidden"]');
    for (var i = 0; i < inputs.length; i++) {
      var name = inputs[i].getAttribute('name') || '';
      if (name && name !== 'listing' && name !== 'redirect_to' && name !== 'form_token' && name.indexOf('csrf') !== -1) {
        return { name: name, value: inputs[i].value };
      }
    }
    // Fallback: first hidden input that looks like a csrf token (CI3 default name pattern).
    for (var j = 0; j < inputs.length; j++) {
      var n = inputs[j].getAttribute('name') || '';
      if (n && n !== 'listing' && n !== 'redirect_to' && n !== 'form_token') {
        return { name: n, value: inputs[j].value };
      }
    }
    return null;
  }

  function init(root) {
    var editor = root.querySelector('[data-rte-editor]');
    var input = root.querySelector('[data-rte-input]');
    var fileInput = root.querySelector('[data-rte-file]');
    var uploadUrl = root.getAttribute('data-upload-url');
    var form = closestForm(root);
    if (!editor || !input || !form) return;

    var savedRange = null;

    function saveSelection() {
      var sel = window.getSelection();
      if (sel && sel.rangeCount > 0) {
        var r = sel.getRangeAt(0);
        if (editor.contains(r.commonAncestorContainer)) savedRange = r.cloneRange();
      }
    }

    function restoreSelection() {
      editor.focus();
      if (!savedRange) return;
      var sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(savedRange);
    }

    editor.addEventListener('keyup', saveSelection);
    editor.addEventListener('mouseup', saveSelection);
    editor.addEventListener('mouseleave', saveSelection);
    editor.addEventListener('focus', saveSelection);

    function exec(cmd, value) {
      restoreSelection();
      document.execCommand(cmd, false, value || null);
      editor.focus();
      saveSelection();
    }

    function insertHtml(html) {
      restoreSelection();
      document.execCommand('insertHTML', false, html);
      saveSelection();
    }

    function promptLink() {
      var url = window.prompt('Enter link URL (https://...)');
      if (!url) return;
      url = url.trim();
      if (!/^https?:\/\//i.test(url)) url = 'https://' + url;
      exec('createLink', url);
    }

    function insertImageByUrl() {
      var url = window.prompt('Enter image URL (https://...)');
      if (!url) return;
      url = url.trim();
      if (!/^https?:\/\//i.test(url)) return;
      insertHtml('<img src="' + url.replace(/"/g, '&quot;') + '" alt="" style="max-width:100%;height:auto;border-radius:.5rem;margin:.5rem 0;display:block;">');
    }

    function uploadImage(file) {
      if (!uploadUrl) { insertImageByUrl(); return; }
      var fd = new FormData();
      fd.append('file', file);
      var token = csrf(form);
      if (token) fd.append(token.name, token.value);
      root.classList.add('is-uploading');
      fetch(uploadUrl, {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
      })
        .then(function (r) { return r.json().then(function (j) { return { status: r.status, json: j }; }); })
        .then(function (res) {
          root.classList.remove('is-uploading');
          if (!res.json || !res.json.ok || !res.json.url) {
            window.alert((res.json && res.json.error) ? res.json.error : 'Image upload failed.');
            return;
          }
          // Refresh CSRF token in the form if the server rotated it? (usually not per-request)
          insertHtml('<img src="' + String(res.json.url).replace(/"/g, '&quot;') + '" alt="" style="max-width:100%;height:auto;border-radius:.5rem;margin:.5rem 0;display:block;">');
        })
        .catch(function () {
          root.classList.remove('is-uploading');
          window.alert('Image upload failed. Please try again.');
        });
    }

    root.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-cmd]');
      if (!btn) return;
      e.preventDefault();
      var cmd = btn.getAttribute('data-cmd');
      var val = btn.getAttribute('data-value');
      if (cmd === 'createLink') { promptLink(); return; }
      if (cmd === 'image') {
        if (fileInput && uploadUrl) { fileInput.click(); }
        else { insertImageByUrl(); }
        return;
      }
      if (cmd === 'formatBlock') { exec('formatBlock', val || 'P'); return; }
      exec(cmd, val);
    });

    if (fileInput) {
      fileInput.addEventListener('change', function () {
        var f = fileInput.files && fileInput.files[0];
        if (f) uploadImage(f);
        fileInput.value = '';
      });
    }

    function sync() {
      var html = editor.innerHTML;
      var text = editor.textContent || '';
      if (text.trim() === '' && !/<img\b/i.test(html)) {
        input.value = '';
      } else {
        input.value = html;
      }
    }

    // Keep textarea in sync so native "required" validation sees the value.
    editor.addEventListener('input', sync);
    form.addEventListener('submit', sync);
    sync();
  }

  function boot() {
    var nodes = document.querySelectorAll('[data-rte]');
    for (var i = 0; i < nodes.length; i++) init(nodes[i]);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
