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

    editor.innerHTML = bodyToHtml(source.value);

    editor.addEventListener('click', function (event) {
      var button = event.target.closest('.admin-attachment__remove');
      if (!button || !editor.contains(button)) {
        return;
      }
      event.preventDefault();
      var figure = button.closest('figure');
      if (figure) {
        figure.remove();
      }
    });

    form.addEventListener('submit', function (event) {
      var body = serializeEditor(editor);
      if (!body.trim()) {
        event.preventDefault();
        window.alert('本文を入力してください。');
        editor.focus();
        return;
      }
      source.value = body;
    });

    function upload(input, kind) {
      if (!input.files || !input.files[0]) {
        return;
      }
      var button = document.getElementById(kind === 'video' ? 'insert-video' : 'insert-image');
      var label = button.textContent;
      button.setAttribute('aria-disabled', 'true');
      button.textContent = 'アップロード中…';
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
        })
        .catch(function () {
          window.alert('アップロードできませんでした。');
        })
        .then(function () {
          button.removeAttribute('aria-disabled');
          button.textContent = label;
          input.value = '';
        });
    }

    document.getElementById('body-image').addEventListener('change', function () {
      upload(this, 'image');
    });
    document.getElementById('body-video').addEventListener('change', function () {
      upload(this, 'video');
    });
  }

  if (typeof document !== 'undefined') {
    document.addEventListener('DOMContentLoaded', boot);
  }
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { bodyToHtml: bodyToHtml };
  }
})();
