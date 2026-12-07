/* ============================================
   DEAFBOY — main.js
   ============================================ */

// ---- Navbar scroll effect ----
const navbar = document.getElementById('navbar');
window.addEventListener('scroll', () => {
  navbar.classList.toggle('scrolled', window.scrollY > 40);
});

// ---- Active nav link on scroll ----
const sections  = document.querySelectorAll('section[id]');
const navLinks  = document.querySelectorAll('.nav-links a');

function updateActiveLink() {
  const scrollY = window.scrollY + 100;
  sections.forEach(section => {
    if (scrollY >= section.offsetTop && scrollY < section.offsetTop + section.offsetHeight) {
      navLinks.forEach(link => {
        link.classList.toggle('active', link.getAttribute('href') === `#${section.id}`);
      });
    }
  });
}
window.addEventListener('scroll', updateActiveLink, { passive: true });

// ---- Mobile menu ----
const navToggle = document.getElementById('navToggle');
const navMenu   = document.getElementById('navLinks');

navToggle.addEventListener('click', () => {
  navMenu.classList.toggle('open');
});

document.querySelectorAll('.nav-links a').forEach(link => {
  link.addEventListener('click', () => navMenu.classList.remove('open'));
});

// ---- Mostrar solicitudes de canciones solo durante un evento activo ----
const songRequestReferences = document.querySelectorAll('.song-request-reference');
const songRequestEventName = document.getElementById('songRequestEventName');

function updateSongRequestVisibility() {
  fetch('estado-evento.php', { headers: { Accept: 'application/json' } })
    .then(response => {
      if (!response.ok) throw new Error('No se pudo consultar el estado del evento');
      return response.json();
    })
    .then(event => {
      if (songRequestEventName && typeof event.name === 'string') {
        songRequestEventName.textContent = event.name;
      }
      songRequestReferences.forEach(element => {
        element.hidden = event.active !== true;
      });
    })
    .catch(error => {
      songRequestReferences.forEach(element => { element.hidden = true; });
      console.error('No se pueden mostrar las peticiones de canciones:', error);
    });
}

if (songRequestReferences.length) {
  updateSongRequestVisibility();
  window.setInterval(updateSongRequestVisibility, 15000);
  window.addEventListener('focus', updateSongRequestVisibility);
}

// ---- Últimos vídeos de YouTube ----
const youtubeVideos = document.getElementById('youtubeVideos');

function formatYoutubeDate(value) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat('es-ES', {
    day: 'numeric',
    month: 'short',
    year: 'numeric'
  }).format(date);
}

function renderYoutubeVideos(videos) {
  youtubeVideos.replaceChildren();

  if (!videos.length) {
    const empty = document.createElement('p');
    empty.className = 'youtube-status';
    empty.textContent = 'Los nuevos vídeos aparecerán aquí automáticamente.';
    youtubeVideos.appendChild(empty);
    return;
  }

  videos.forEach(video => {
    const card = document.createElement('article');
    card.className = 'youtube-card';

    const player = document.createElement('iframe');
    player.src = `https://www.youtube.com/embed/${encodeURIComponent(video.id)}`;
    player.title = video.title;
    player.loading = 'lazy';
    player.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
    player.allowFullscreen = true;
    // YouTube requiere el Referer (Error 153 sin él); el sitio usa Referrer-Policy: same-origin
    player.referrerPolicy = 'strict-origin-when-cross-origin';

    const info = document.createElement('div');
    info.className = 'youtube-card-info';

    const title = document.createElement('h3');
    const videoLink = document.createElement('a');
    videoLink.href = `https://www.youtube.com/watch?v=${encodeURIComponent(video.id)}`;
    videoLink.target = '_blank';
    videoLink.rel = 'noopener noreferrer';
    videoLink.textContent = video.title;
    title.appendChild(videoLink);

    const date = document.createElement('time');
    date.dateTime = video.published;
    date.textContent = formatYoutubeDate(video.published);

    info.append(title, date);
    card.append(player, info);
    youtubeVideos.appendChild(card);
  });
}

if (youtubeVideos) {
  fetch('youtube.php', { headers: { Accept: 'application/json' } })
    .then(response => {
      if (!response.ok) throw new Error('No se pudo cargar YouTube');
      return response.json();
    })
    .then(data => renderYoutubeVideos(Array.isArray(data.videos) ? data.videos : []))
    .catch(() => renderYoutubeVideos([]));
}

// ---- Scroll reveal ----
const revealEls = document.querySelectorAll(
  '.about-grid, .mix-card, .event-item, .contact-grid, .music-links, .platform-link'
);

revealEls.forEach(el => el.classList.add('reveal'));

const observer = new IntersectionObserver(entries => {
  entries.forEach(entry => {
    if (entry.isIntersecting) {
      entry.target.classList.add('visible');
      observer.unobserve(entry.target);
    }
  });
}, { threshold: 0.12 });

revealEls.forEach(el => observer.observe(el));

// ---- Contact form (basic client-side feedback) ----
const contactForm = document.getElementById('contactForm');
if (contactForm) {
  contactForm.addEventListener('submit', function (e) {
    e.preventDefault();

    const name    = this.name.value.trim();
    const email   = this.email.value.trim();
    const message = this.message.value.trim();

    if (!name || !email || !message) return;

    const btn = this.querySelector('button[type="submit"] span');
    btn.textContent = '¡Mensaje enviado!';
    this.reset();

    setTimeout(() => { btn.textContent = 'Enviar mensaje'; }, 3500);
  });
}

// ============================================================
// ---- Analíticas de visitantes (tracker.php) ----
// Recopila: pageview, tiempo en página, secciones vistas,
// clics en música/redes sociales y envío de contacto.
// ============================================================
(function () {
  'use strict';

  var ENDPOINT = 'registro.php';
  var geoConsent = localStorage.getItem('dbv_geo_consent') === 'accepted' ? 1 : 0;

  // Detectar si es visitante nuevo (localStorage)
  var isNew = localStorage.getItem('dbv_visit') ? 0 : 1;
  if (isNew) localStorage.setItem('dbv_visit', '1');

  var t0 = Date.now();

  function send(payload) {
    var data = Object.assign({
      // Solo la ruta: los parámetros de la URL podrían contener datos personales
      page     : location.pathname,
      referrer : document.referrer,
      screen   : screen.width + 'x' + screen.height,
      language : navigator.language || '',
      isNew    : isNew,
      geoConsent: geoConsent
    }, payload);

    var body = JSON.stringify(data);

    // sendBeacon no bloquea la página; fetch como fallback
    if (navigator.sendBeacon) {
      navigator.sendBeacon(ENDPOINT, body);
    } else {
      fetch(ENDPOINT, { method: 'POST', body: body, keepalive: true }).catch(function () {});
    }
  }

  var geoBanner = document.getElementById('geoConsent');
  if (geoBanner) {
    var geoChoice = localStorage.getItem('dbv_geo_consent');
    if (!geoChoice || location.hash === '#privacy-settings') geoBanner.hidden = false;

    document.getElementById('geoConsentAccept').addEventListener('click', function () {
      localStorage.setItem('dbv_geo_consent', 'accepted');
      geoConsent = 1;
      geoBanner.hidden = true;
      send({ event: 'geo_consent' });
    });

    document.getElementById('geoConsentReject').addEventListener('click', function () {
      localStorage.setItem('dbv_geo_consent', 'rejected');
      geoConsent = 0;
      geoBanner.hidden = true;
    });

    var geoSettings = document.getElementById('geoConsentSettings');
    if (geoSettings) {
      geoSettings.addEventListener('click', function () { geoBanner.hidden = false; });
    }
  }

  // Pageview al cargar
  send({ event: 'pageview' });

  // Tiempo en página al salir
  window.addEventListener('pagehide', function () {
    send({ event: 'leave', timeOnPage: Math.round((Date.now() - t0) / 1000) });
  });

  // Secciones vistas (home, about, music, events, contact)
  if ('IntersectionObserver' in window) {
    var secObs = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          send({ event: 'section', section: entry.target.id });
          secObs.unobserve(entry.target);
        }
      });
    }, { threshold: 0.4 });
    document.querySelectorAll('section[id]').forEach(function (s) { secObs.observe(s); });
  }

  // Clics en plataformas musicales y redes sociales
  document.addEventListener('click', function (e) {
    var pl = e.target.closest('.platform-link');
    if (pl) {
      send({ event: 'click_music', section: pl.textContent.trim().slice(0, 40) });
    }
    var sl = e.target.closest('.social-links a, .social-link, [class*="social"] a');
    if (sl) {
      var label = sl.getAttribute('aria-label') || sl.title || sl.textContent.trim() || '';
      send({ event: 'click_social', section: label.slice(0, 40) });
    }
  });

  // Envío del formulario de contacto
  var cForm = document.getElementById('contactForm');
  if (cForm) {
    cForm.addEventListener('submit', function () {
      send({ event: 'contact_submit' });
    });
  }
}());
