(function () {
  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char];
    });
  }

  function isBlogFile(url, kind) {
    var match = /^images\/blog\/[a-z0-9]+\.(jpg|jpeg|png|webp|gif|mp4|webm|mov)$/i.exec(url || '');
    if (!match) {
      return false;
    }
    if (kind === 'video') {
      return /\.(mp4|webm|mov)$/i.test(url);
    }
    return /\.(jpg|jpeg|png|webp|gif)$/i.test(url);
  }

  function textToParagraphs(text) {
    return String(text || '').split(/\n{2,}/).map(function (block) {
      var trimmed = block.replace(/^\n+|\n+$/g, '');
      if (!trimmed.trim()) {
        return '';
      }
      return '<p>' + escapeHtml(trimmed).replace(/\n/g, '<br>') + '</p>';
    }).join('');
  }

  function attachmentHtml(kind, url) {
    var media = kind === 'video'
      ? '<video src="' + escapeHtml(url) + '" controls playsinline preload="metadata"></video>'
      : '<img src="' + escapeHtml(url) + '" alt="写真">';
    return '<figure class="admin-attachment" contenteditable="false" data-kind="' + kind + '" data-url="' + escapeHtml(url) + '">' +
      media +
      '<button type="button" class="admin-attachment__remove">外す</button>' +
    '</figure>';
  }

  function bodyToHtml(text) {
    var source = String(text || '');
    var pattern = /!\[([^\]]*)\]\(([^)\s]+)\)|@\[video\]\(([^)\s]+)\)/g;
    var html = '';
    var last = 0;
    var match;
    while ((match = pattern.exec(source))) {
      html += textToParagraphs(source.slice(last, match.index));
      if (match[2] && isBlogFile(match[2], 'image')) {
        html += attachmentHtml('image', match[2]);
      } else if (match[3] && isBlogFile(match[3], 'video')) {
        html += attachmentHtml('video', match[3]);
      } else {
        html += textToParagraphs(match[0]);
      }
      last = match.index + match[0].length;
    }
    html += textToParagraphs(source.slice(last));
    return html;
  }

  function paragraphText(node) {
    var text = '';
    node.childNodes.forEach(function (child) {
      if (child.nodeType === 3) {
        text += child.textContent;
      } else if (child.nodeType === 1 && child.tagName === 'BR') {
        text += '\n';
      } else if (child.nodeType === 1) {
        text += paragraphText(child);
      }
    });
    return text.replace(/\u00a0/g, ' ').replace(/[ \t]+\n/g, '\n').trim();
  }

  function serializeEditor(editor) {
    var chunks = [];
    function walk(node) {
      node.childNodes.forEach(function (child) {
        if (child.nodeType === 3) {
          var plain = child.textContent.replace(/\u00a0/g, ' ').trim();
          if (plain) {
            chunks.push(plain);
          }
          return;
        }
        if (child.nodeType !== 1) {
          return;
        }
        if (child.tagName === 'FIGURE' && child.classList.contains('admin-attachment')) {
          var url = child.getAttribute('data-url') || '';
          var kind = child.getAttribute('data-kind') === 'video' ? 'video' : 'image';
          if (!isBlogFile(url, kind)) {
            return;
          }
          chunks.push(kind === 'video' ? '@[video](' + url + ')' : '![](' + url + ')');
          return;
        }
        if (child.tagName === 'P' || child.tagName === 'DIV') {
          if (child.querySelector('figure')) {
            walk(child);
            return;
          }
          var text = paragraphText(child);
          if (text) {
            chunks.push(text);
          }
          return;
        }
        if (child.tagName !== 'BR') {
          walk(child);
        }
      });
    }
    walk(editor);
    return chunks.join('\n\n');
  }

  function placeCaretAfter(node) {
    var selection = window.getSelection();
    var range = document.createRange();
    range.setStartAfter(node);
    range.collapse(true);
    selection.removeAllRanges();
    selection.addRange(range);
  }

  function insertAttachment(editor, kind, url) {
    var holder = document.createElement('div');
    holder.innerHTML = attachmentHtml(kind, url);
    var figure = holder.firstChild;
    var selection = window.getSelection();
    if (selection && selection.rangeCount && editor.contains(selection.anchorNode)) {
      var range = selection.getRangeAt(0);
      range.deleteContents();
      range.insertNode(figure);
      placeCaretAfter(figure);
    } else {
      editor.appendChild(figure);
      placeCaretAfter(figure);
    }
    editor.focus();
  }

  function boot() {
    var editor = document.getElementById('body-editor');
    var source = document.getElementById('body');
    var form = editor && editor.closest('form');
    if (!editor || !source || !form) {
      return;
    }

    function syncEmpty() {
      var text = editor.textContent.replace(/\u00a0/g, ' ').trim();
      editor.classList.toggle('is-empty', text === '' && !editor.querySelector('.admin-attachment'));
    }

    editor.innerHTML = bodyToHtml(source.value);
    syncEmpty();
    editor.addEventListener('input', syncEmpty);

    editor.addEventListener('click', function (event) {
      var button = event.target.closest('.admin-attachment__remove');
      if (!button || !editor.contains(button)) {
        return;
      }
      event.preventDefault();
      var figure = button.closest('figure');
      if (figure) {
        figure.remove();
        syncEmpty();
      }
    });

    var modal = document.getElementById('publish-modal');
    var status = document.getElementById('published');

    function closeModal() {
      if (!modal) {
        return;
      }
      modal.hidden = true;
      if (status) {
        status.focus();
      }
    }

    function openModal() {
      if (!modal) {
        return;
      }
      modal.hidden = false;
      var confirmButton = document.getElementById('publish-confirm');
      if (confirmButton) {
        confirmButton.focus();
      }
    }

    if (modal) {
      modal.addEventListener('click', function (event) {
        if (event.target.closest('[data-close-modal]')) {
          closeModal();
        }
      });
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.hidden) {
          closeModal();
        }
      });
      document.getElementById('publish-confirm').addEventListener('click', function () {
        form.dataset.confirmed = '1';
        closeModal();
        if (typeof form.requestSubmit === 'function') {
          form.requestSubmit();
        } else {
          form.submit();
        }
      });
    }

    form.addEventListener('submit', function (event) {
      var body = serializeEditor(editor);
      if (!body.trim()) {
        event.preventDefault();
        form.dataset.confirmed = '';
        window.alert('本文を入力してください。');
        editor.focus();
        return;
      }
      source.value = body;
      if (status && status.value === '1' && form.dataset.confirmed !== '1') {
        event.preventDefault();
        openModal();
      }
    });

    function upload(input, kind) {
      if (!input.files || !input.files[0]) {
        return;
      }
      var button = document.getElementById(kind === 'video' ? 'insert-video' : 'insert-image');
      var text = button.querySelector('.admin-editor-tool__text');
      var label = text ? text.textContent : button.textContent;
      button.setAttribute('aria-disabled', 'true');
      if (text) {
        text.textContent = 'アップロード中…';
      }
      var data = new FormData();
      data.append('csrf', form.querySelector('input[name="csrf"]').value);
      data.append('action', 'upload-media');
      data.append('file', input.files[0]);
      fetch('admin.php', { method: 'POST', body: data, credentials: 'same-origin' })
        .then(function (response) { return response.json(); })
        .then(function (json) {
          if (!json || !json.url) {
            window.alert((json && json.error) || 'アップロードできませんでした。');
            return;
          }
          insertAttachment(editor, kind, json.url);
          syncEmpty();
        })
        .catch(function () {
          window.alert('アップロードできませんでした。');
        })
        .then(function () {
          button.removeAttribute('aria-disabled');
          if (text) {
            text.textContent = label;
          }
          input.value = '';
        });
    }

    document.getElementById('body-image').addEventListener('change', function () {
      upload(this, 'image');
    });
    document.getElementById('body-video').addEventListener('change', function () {
      upload(this, 'video');
    });

    var cover = document.getElementById('image');
    var frame = document.getElementById('image-frame');
    var clearCover = document.getElementById('image-clear');
    var removeCover = document.getElementById('remove-image');
    var preview = frame ? frame.querySelector('.admin-image-preview') : null;

    function showCover(src) {
      if (!preview || !frame || !clearCover) {
        return;
      }
      preview.src = src;
      preview.hidden = false;
      frame.classList.add('has-image');
      clearCover.hidden = false;
    }

    function clearCoverImage() {
      if (!preview || !frame || !clearCover || !cover || !removeCover) {
        return;
      }
      preview.removeAttribute('src');
      preview.hidden = true;
      frame.classList.remove('has-image');
      clearCover.hidden = true;
      cover.value = '';
      removeCover.value = '1';
    }

    if (cover && frame && clearCover && removeCover && preview) {
      cover.addEventListener('change', function () {
        var file = cover.files && cover.files[0];
        if (!file) {
          return;
        }
        removeCover.value = '0';
        var reader = new FileReader();
        reader.onload = function () {
          showCover(String(reader.result || ''));
        };
        reader.readAsDataURL(file);
      });
      clearCover.addEventListener('click', function (event) {
        event.preventDefault();
        clearCoverImage();
      });
    }
  }

  if (typeof document !== 'undefined') {
    document.addEventListener('DOMContentLoaded', boot);
  }
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { bodyToHtml: bodyToHtml };
  }
})();
