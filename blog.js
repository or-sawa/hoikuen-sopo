(function () {
  var listEl = document.getElementById('list');
  var rootEl = document.getElementById('post-root');
  var emptyEl = document.getElementById('blog-empty');
  var leadEl = document.querySelector('.sopo-blog__lead');
  var labelEl = document.getElementById('list-label');

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char];
    });
  }

  function isSafeUrl(url) {
    if (/^(https?:\/\/)/i.test(url)) {
      return true;
    }
    return /^[a-z0-9._~/?#=&%-]+$/i.test(url) && url.charAt(0) !== '/' && url.indexOf('..') === -1;
  }

  function formatDate(iso) {
    var match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
    if (!match) {
      return '';
    }
    return Number(match[1]) + '年' + Number(match[2]) + '月' + Number(match[3]) + '日';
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

  function renderBody(text) {
    return String(text || '').split(/\n{2,}/).map(function (block) {
      var html = escapeHtml(block).replace(/\n/g, '<br>');
      html = html.replace(/!\[([^\]]*)\]\(([^)\s]+)\)/g, function (all, alt, url) {
        if (!isBlogFile(url, 'image')) {
          return all;
        }
        return '<img data-src="' + escapeHtml(url) + '" alt="' + (alt || '写真') + '" decoding="async" loading="lazy">';
      });
      html = html.replace(/@\[video\]\(([^)\s]+)\)/g, function (all, url) {
        if (!isBlogFile(url, 'video')) {
          return all;
        }
        return '<video controls playsinline preload="none" data-src="' + escapeHtml(url) + '"></video>';
      });
      html = html.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, function (all, label, url) {
        if (!isSafeUrl(url)) {
          return label;
        }
        var external = /^https?:/i.test(url);
        var attrs = external ? ' target="_blank" rel="noopener noreferrer"' : '';
        return '<a href="' + escapeHtml(url) + '"' + attrs + '>' + label + '</a>';
      });
      return '<p>' + html + '</p>';
    }).join('');
  }

  function showVideoThumbnail(video) {
    var src = video.getAttribute('data-src');
    if (!src || video.getAttribute('src')) {
      return;
    }
    video.preload = 'auto';
    video.playsInline = true;
    video.src = src;

    var painted = false;
    function frameHasPicture(canvas) {
      try {
        var data = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
        var step = Math.max(4, (Math.floor(data.length / 200) >> 2) << 2);
        var sum = 0;
        var count = 0;
        var i;
        for (i = 0; i < data.length; i += step) {
          sum += data[i] + data[i + 1] + data[i + 2];
          count += 1;
        }
        return count > 0 && (sum / count) > 18;
      } catch (e) {
        return true;
      }
    }
    function unmute() {
      video.muted = false;
      video.removeAttribute('muted');
    }
    function paint() {
      if (painted || !video.videoWidth || !video.videoHeight) {
        return;
      }
      painted = true;
      var maxW = 960;
      var scale = video.videoWidth > maxW ? maxW / video.videoWidth : 1;
      var canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
      canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
      var hasPicture = false;
      try {
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        hasPicture = frameHasPicture(canvas);
        if (hasPicture) {
          video.setAttribute('poster', canvas.toDataURL('image/jpeg', 0.82));
        }
      } catch (e) {}
      if (!hasPicture && !video.getAttribute('data-thumb-play')) {
        painted = false;
        video.setAttribute('data-thumb-play', '1');
        video.muted = true;
        video.setAttribute('muted', '');
        video.addEventListener('timeupdate', function onTime() {
          video.removeEventListener('timeupdate', onTime);
          video.pause();
          window.requestAnimationFrame(paint);
        });
        var playing = video.play();
        if (playing && playing.catch) {
          playing.catch(unmute);
        }
        return;
      }
      video.pause();
      unmute();
      if (hasPicture && video.currentTime > 0) {
        try {
          video.currentTime = 0;
        } catch (err) {}
      }
    }

    video.addEventListener('loadeddata', function () {
      var nudge = video.duration > 0.25 ? 0.1 : 0;
      if (!nudge) {
        window.requestAnimationFrame(paint);
        return;
      }
      video.addEventListener('seeked', function onSeeked() {
        video.removeEventListener('seeked', onSeeked);
        window.requestAnimationFrame(paint);
      });
      try {
        video.currentTime = nudge;
      } catch (e) {
        window.requestAnimationFrame(paint);
      }
    });
  }

  function activateMedia(root) {
    var firstImage = true;
    root.querySelectorAll('img[data-src],video[data-src]').forEach(function (el) {
      if (el.getAttribute('src') || el.getAttribute('poster')) {
        return;
      }
      if (el.tagName === 'VIDEO') {
        showVideoThumbnail(el);
        return;
      }
      if (firstImage && el.tagName === 'IMG') {
        el.setAttribute('fetchpriority', 'high');
        el.loading = 'eager';
        firstImage = false;
      }
      el.src = el.getAttribute('data-src');
    });
  }

  function showFromHash() {
    var hash = (location.hash || '').replace(/^#/, '');
    var opened = false;
    rootEl.querySelectorAll('.sopo-blog__post').forEach(function (post) {
      var match = hash !== '' && hash !== 'list' && post.id === hash;
      if (match) {
        activateMedia(post);
        opened = true;
      }
      post.hidden = !match;
    });
    listEl.hidden = opened;
    if (!opened) {
      activateMedia(listEl);
    }
    if (leadEl) {
      leadEl.hidden = opened;
    }
    if (labelEl) {
      labelEl.hidden = opened || listEl.children.length === 0;
    }
    if (emptyEl) {
      emptyEl.hidden = opened || listEl.children.length > 0;
    }
  }

  function render(posts) {
    var published = posts.filter(function (post) {
      return post && post.published !== false && post.title;
    }).sort(function (a, b) {
      var byDate = String(b.date).localeCompare(String(a.date));
      if (byDate !== 0) {
        return byDate;
      }
      return (Number(b.created) || 0) - (Number(a.created) || 0);
    });

    listEl.innerHTML = published.map(function (post, index) {
      var thumb = post.image
        ? '<img data-src="' + escapeHtml(post.image) + '" alt="" width="1000" height="620" decoding="async" loading="' + (index === 0 ? 'eager' : 'lazy') + '">'
        : '';
      var thumbClass = post.image ? 'sopo-blog__thumb' : 'sopo-blog__thumb sopo-blog__thumb--empty';
      return '<a class="sopo-blog__card" href="#' + escapeHtml(post.id) + '">' +
        '<div class="' + thumbClass + '">' +
          thumb +
          '<time class="sopo-blog__date" datetime="' + escapeHtml(post.date) + '">' + escapeHtml(formatDate(post.date)) + '</time>' +
        '</div>' +
        '<div class="sopo-blog__card-body">' +
          '<h2>' + escapeHtml(post.title) + '</h2>' +
          '<span class="sopo-blog__more">続きを読む</span>' +
        '</div>' +
      '</a>';
    }).join('');

    rootEl.innerHTML = published.map(function (post) {
      var image = post.image
        ? '<div class="sopo-blog__post-visual"><img data-src="' + escapeHtml(post.image) + '" alt="" width="1000" height="620" decoding="async"></div>'
        : '';
      return '<article class="sopo-blog__post" id="' + escapeHtml(post.id) + '" hidden>' +
        image +
        '<div class="sopo-blog__post-body">' +
          '<p class="sopo-blog__meta"><time datetime="' + escapeHtml(post.date) + '">' + escapeHtml(formatDate(post.date)) + '</time></p>' +
          '<h1>' + escapeHtml(post.title) + '</h1>' +
          renderBody(post.body) +
          '<a class="sopo-blog__back" href="#list">記事一覧へ戻る</a>' +
        '</div>' +
      '</article>';
    }).join('');

    showFromHash();
  }

  fetch('data/posts.json?t=' + Date.now(), { cache: 'no-store' })
    .then(function (response) {
      if (!response.ok) {
        throw new Error('failed');
      }
      return response.json();
    })
    .then(render)
    .catch(function () {
      if (emptyEl) {
        emptyEl.hidden = false;
        emptyEl.textContent = '記事を読み込めませんでした。';
      }
    });

  window.addEventListener('hashchange', function () {
    showFromHash();
    window.scrollTo(0, 0);
  });
})();
