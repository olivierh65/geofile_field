/**
 * @file
 * Aperçu Leaflet de la fiche de contrôle trace.
 *
 * Utilise le renderer de production : SVG pour les traces éditables,
 * Canvas pour les fonds non éditables.
 */
(function (Drupal, drupalSettings, once) {
  'use strict';

  Drupal.behaviors.geofileTraceInspect = {
    attach: function (context) {
      var maps = (drupalSettings && drupalSettings.geofileTraceInspect) || {};
      Object.keys(maps).forEach(function (mapId) {
        var el = document.getElementById(mapId);
        if (!el || (context !== document && !context.contains(el))) {
          return;
        }
        once('geofile-trace-inspect', el).forEach(function () {
          initPreview(el, maps[mapId]);
        });
      });
    }
  };

  function initPreview(el, cfg) {
    cfg = cfg || {};
    if (typeof L === 'undefined') {
      el.innerHTML = '<p>Leaflet indisponible.</p>';
      return;
    }
    var isBackground = cfg.renderer === 'canvas';
    var map = L.map(el).setView([46.5, 2.5], 5);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; OpenStreetMap'
    }).addTo(map);

    var renderer = isBackground ? L.canvas({ tolerance: 10 }) : L.svg();
    var style = cfg.style && typeof cfg.style === 'object' ? cfg.style : {};
    var base = isBackground
      ? Object.assign({ color: '#6c757d', weight: 3 }, style)
      : Object.assign({ color: '#c0392b', weight: 5 }, style);

    if (cfg.geojson && cfg.geojson.type) {
      try {
        var layer = L.geoJSON(cfg.geojson, {
          renderer: renderer,
          style: function () { return base; },
          pointToLayer: function (f, latlng) {
            return L.circleMarker(latlng, Object.assign({ renderer: renderer }, base));
          },
          onEachFeature: function (f, sub) {
            if (cfg.label) {
              sub.bindTooltip(String(cfg.label), { sticky: !isBackground });
            }
          }
        }).addTo(map);
        var b = layer.getBounds();
        if (b && b.isValid()) {
          map.fitBounds(b);
          return;
        }
      }
      catch (e) {
        // Retombe sur la bbox ci-dessous.
      }
    }
    // Fallback : rectangle de bbox (géométrie volumineuse ou illisible).
    var bbox = cfg.bbox || null;
    if (bbox && bbox.length === 4) {
      var bounds = L.latLngBounds([bbox[1], bbox[0]], [bbox[3], bbox[2]]);
      L.rectangle(bounds, Object.assign({ renderer: renderer }, base)).addTo(map);
      map.fitBounds(bounds);
    }
  }

})(Drupal, drupalSettings, once);
