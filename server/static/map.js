// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.1, last updated 2026-12-22
//
// Public flight map: asks mapdata.php for what is in view after every move and
// draws numbered clusters or, close in, the flight paths. Data from the server
// is only ever put on the page as text, never as HTML.
'use strict';

(function () {
  const COLORS = ['#e6194b', '#3cb44b', '#4363d8', '#f58231', '#911eb4', '#008080',
                  '#f032e6', '#9a6324', '#800000', '#808000', '#000075', '#46a0c8'];
  const status = document.getElementById('status');

  const map = L.map('map', { worldCopyJump: true, minZoom: 2, maxZoom: 19 });
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    referrerPolicy: 'strict-origin-when-cross-origin',     // OSM asks for a Referer
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
  }).addTo(map);
  const layer = L.layerGroup().addTo(map);

  let seq = 0;
  let timer = null;

  function el(tag, cls, text) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }

  function when(ts) {
    return new Date(ts * 1000).toLocaleString(undefined,
      { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
  }

  function duration(s) {
    if (s < 60) return s + ' s';
    const m = Math.round(s / 60);
    return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + (m % 60) + ' min';
  }

  function popup(f) {
    const box = el('div', 'flight');
    box.appendChild(el('b', '', [f.maker, f.type].filter(Boolean).join(' ') || 'Drone'));
    const rows = [
      ['Remote ID', f.id],
      ['Seen', when(f.start)],
      ['Flight', duration(f.end - f.start) + ', ' + f.n + ' positions'],
    ];
    if (f.max_h !== null) rows.push(['Highest', f.max_h + ' m above takeoff']);
    for (const [k, v] of rows) {
      const r = el('div');
      r.appendChild(el('span', 'k', k + ': '));
      r.appendChild(el('span', '', v));
      box.appendChild(r);
    }
    return box;
  }

  function size(count) {
    return count < 10 ? 30 : count < 100 ? 36 : count < 1000 ? 44 : 52;
  }

  function drawClusters(items) {
    for (const [count, lat, lon, s, w, n, e] of items) {
      const d = size(count);
      const icon = L.divIcon({
        className: 'cluster ' + (count < 10 ? 'c1' : count < 100 ? 'c2' : 'c3'),
        html: '<span>' + String(Math.trunc(count)) + '</span>',       // a number, never server text
        iconSize: [d, d],
      });
      const m = L.marker([lat, lon], { icon, keyboard: true,
        title: count + (count === 1 ? ' flight' : ' flights') }).addTo(layer);
      m.on('click', () => {
        const b = L.latLngBounds([s, w], [n, e]);
        if (b.getNorth() - b.getSouth() < 1e-4 && b.getEast() - b.getWest() < 1e-4) {
          map.setView(b.getCenter(), Math.max(map.getZoom() + 3, 16));
        } else {
          map.fitBounds(b.pad(0.2), { maxZoom: 18 });
        }
      });
    }
  }

  function drawTracks(items) {
    items.forEach((f, i) => {
      if (!f.path.length) return;
      const color = COLORS[i % COLORS.length];
      const line = L.polyline(f.path, { color, weight: 3, opacity: 0.85 }).addTo(layer);
      const start = L.circleMarker(f.path[0], { radius: 6, color: '#fff', weight: 2,
        fillColor: color, fillOpacity: 1 }).addTo(layer);
      const end = L.circleMarker(f.path[f.path.length - 1], { radius: 4, color,
        weight: 2, fillColor: '#fff', fillOpacity: 1 }).addTo(layer);
      for (const x of [line, start, end]) x.bindPopup(() => popup(f));
      line.on('mouseover', () => line.setStyle({ weight: 6 }));
      line.on('mouseout', () => line.setStyle({ weight: 3 }));
    });
  }

  function view() {
    const b = map.getBounds();
    const w = Math.max(-180, b.getWest()), e = Math.min(180, b.getEast());
    return [w, Math.max(-90, b.getSouth()), e, Math.min(90, b.getNorth())]
      .map(v => v.toFixed(6)).join(',');
  }

  async function fetchData(bbox, z) {
    const r = await fetch('mapdata.php?bbox=' + encodeURIComponent(bbox) + '&z=' + z,
      { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const j = await r.json().catch(() => ({ ok: false, error: 'bad reply' }));
    if (!r.ok || !j.ok) throw new Error(j.error || ('HTTP ' + r.status));
    return j;
  }

  async function load() {
    const my = ++seq;
    const z = map.getZoom();
    try {
      const j = await fetchData(view(), z);
      if (my !== seq) return;                    // the map moved again meanwhile
      layer.clearLayers();
      if (j.mode === 'tracks') {
        drawTracks(j.items);
        status.textContent = j.items.length + (j.items.length === 1 ? ' flight path' : ' flight paths') + ' in view';
      } else {
        drawClusters(j.items);
        status.textContent = j.total + (j.total === 1 ? ' flight' : ' flights') + ' in view'
          + (j.total ? ', zoom in to see the paths' : '');
      }
    } catch (err) {
      if (my === seq) status.textContent = 'Could not load flights: ' + err.message;
    }
    saveView();
  }

  function saveView() {
    const c = map.getCenter();
    history.replaceState(null, '', '#' + map.getZoom() + '/' + c.lat.toFixed(5) + '/' + c.lng.toFixed(5));
  }

  map.on('moveend', () => { clearTimeout(timer); timer = setTimeout(load, 250); });

  // Start where the address says, else around all flights.
  function fromHash() {
    const m = /^#(\d{1,2})\/(-?\d{1,2}(?:\.\d+)?)\/(-?\d{1,3}(?:\.\d+)?)$/.exec(location.hash);
    if (m) map.setView([+m[2], +m[3]], +m[1]);
    return !!m;
  }
  window.addEventListener('hashchange', fromHash);    // a link or edit to the address
  if (!fromHash()) {
    map.setView([20, 0], 2);
    fetchData('-180,-90,180,90', 2).then(j => {
      if (!j.items.length) return;
      let b = null;
      for (const [, , , s, w, n, e] of j.items) {
        const cb = L.latLngBounds([s, w], [n, e]);
        b = b ? b.extend(cb) : cb;
      }
      map.fitBounds(b.pad(0.3), { maxZoom: 11 });
    }).catch(() => {});
  }
})();
