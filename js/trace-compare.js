/**
 * @file
 * Carte comparative des versions (révisions) d'une trace.
 *
 * - Chaque version cochée est dessinée avec sa couleur (modifiable via
 *   la colonne Couleur) ; décocher masque la couche et recentre.
 * - Mode "différences uniquement" : ne montre que les parties modifiées
 *   par rapport à la version affichée la plus ancienne (tolérance en m).
 */
(function (Drupal, drupalSettings, once) {
  'use strict';

  Drupal.behaviors.geofileTraceCompare = {
    attach: function (context) {
      var maps = (drupalSettings && drupalSettings.geofileTraceCompare) || {};
      Object.keys(maps).forEach(function (mapId) {
        var el = document.getElementById(mapId);
        if (!el || (context !== document && !context.contains(el))) {
          return;
        }
        once('geofile-trace-compare', el).forEach(function () {
          initCompare(el, mapId, maps[mapId]);
        });
      });
    }
  };

  function initCompare(el, mapId, cfg) {
    cfg = cfg || {};
    if (typeof L === 'undefined') {
      el.innerHTML = '<p>Leaflet indisponible.</p>';
      return;
    }
    var map = L.map(el).setView([46.5, 2.5], 5);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; OpenStreetMap'
    }).addTo(map);

    var versionsById = {};
    (cfg.versions || []).forEach(function (v) {
      versionsById[v.vid] = v;
    });

    var layers = {};
    Object.keys(versionsById).forEach(function (vid) {
      var layer = buildLayer(versionsById[vid]);
      if (layer) {
        layers[vid] = layer;
        if (versionsById[vid].checked) {
          layer.addTo(map);
        }
      }
    });
    fitLayers(layers, map);

    // Cases à cocher du tableau des versions.
    var boxes = document.querySelectorAll(
      'input.geofile-compare-toggle[data-compare-map="' + mapId + '"]'
    );
    Array.prototype.forEach.call(boxes, function (box) {
      box.addEventListener('change', function () {
        var vid = box.getAttribute('data-vid');
        versionsById[vid].checked = box.checked;
        if (diffOn) {
          refreshDiff();
          return;
        }
        var layer = layers[vid];
        if (!layer) {
          return;
        }
        if (box.checked) {
          layer.addTo(map);
        }
        else {
          map.removeLayer(layer);
        }
        fitLayers(layers, map);
      });
    });

    // Sélecteurs de couleur (colonne Couleur) : recolorie la version.
    var colors = document.querySelectorAll(
      'input.geofile-compare-color[data-compare-map="' + mapId + '"]'
    );
    Array.prototype.forEach.call(colors, function (input) {
      input.addEventListener('input', function () {
        var vid = input.getAttribute('data-vid');
        var v = versionsById[vid];
        if (!v) {
          return;
        }
        v.color = input.value;
        if (layers[vid] && typeof layers[vid].setStyle === 'function') {
          try {
            layers[vid].setStyle({ color: v.color });
          }
          catch (e) {}
        }
        if (diffOn) {
          refreshDiff();
        }
      });
    });

    // ---- Mode "différences uniquement" ----
    var diffOn = false;
    var diffLayers = {};
    var toggleBtn = document.querySelector(
      '.geofile-compare-diff-toggle[data-compare-map="' + mapId + '"]'
    );
    var toleranceInput = document.querySelector(
      '.geofile-compare-tolerance[data-compare-map="' + mapId + '"]'
    );
    var resultBox = document.querySelector(
      '.geofile-compare-diff-result[data-compare-map="' + mapId + '"]'
    );
    var toggleLabel = toggleBtn ? toggleBtn.value || toggleBtn.textContent : '';

    if (toggleBtn) {
      toggleBtn.addEventListener('click', function (ev) {
        ev.preventDefault();
        if (diffOn) {
          disableDiff();
        }
        else {
          enableDiff();
        }
      });
    }
    if (toleranceInput) {
      toleranceInput.addEventListener('input', function () {
        if (diffOn) {
          refreshDiff();
        }
      });
    }

    function getTolerance() {
      var t = toleranceInput ? parseFloat(toleranceInput.value) : 10;
      if (isNaN(t) || t < 0) {
        t = 0;
      }
      return t;
    }

    function visibleVersions() {
      return Object.keys(versionsById)
        .map(function (vid) { return versionsById[vid]; })
        .filter(function (v) { return v.checked && layers[v.vid]; })
        .sort(function (a, b) { return a.vid - b.vid; });
    }

    function setToggleLabel(on) {
      if (!toggleBtn) {
        return;
      }
      var label = on ? 'Réafficher les versions complètes' : toggleLabel;
      if ('value' in toggleBtn && toggleBtn.tagName === 'INPUT') {
        toggleBtn.value = label;
      }
      else if (toggleBtn.tagName === 'BUTTON') {
        toggleBtn.textContent = label;
      }
      else {
        toggleBtn.value = label;
      }
    }

    function enableDiff() {
      var visible = visibleVersions();
      if (visible.length < 2) {
        setResult('<p>Cochez au moins <strong>2 versions</strong> pour comparer leurs différences.</p>');
        return;
      }
      diffOn = true;
      setToggleLabel(true);
      refreshDiff();
    }

    function disableDiff() {
      diffOn = false;
      setToggleLabel(false);
      Object.keys(diffLayers).forEach(function (vid) {
        map.removeLayer(diffLayers[vid]);
      });
      diffLayers = {};
      Object.keys(layers).forEach(function (vid) {
        var shouldShow = !!(versionsById[vid] && versionsById[vid].checked);
        if (shouldShow) {
          layers[vid].addTo(map);
        }
        else {
          map.removeLayer(layers[vid]);
        }
      });
      setResult('');
      fitLayers(layers, map);
    }

    function refreshDiff() {
      Object.keys(diffLayers).forEach(function (vid) {
        map.removeLayer(diffLayers[vid]);
      });
      diffLayers = {};
      var visible = visibleVersions();
      if (visible.length < 2) {
        setResult('<p>Cochez au moins <strong>2 versions</strong> pour comparer leurs différences.</p>');
        return;
      }
      var tolerance = getTolerance();
      var ref = visible[0];
      var refSegs = referenceSegments(ref);
      var lines = [];
      lines.push('<p>Référence : <strong>' + escapeHtml(ref.label || ('Rév #' + ref.vid)) + '</strong> (la plus ancienne affichée) — tolérance ' + tolerance + ' m.</p>');
      lines.push('<ul>');
      var anyDiff = false;
      visible.slice(1).forEach(function (v) {
        var res = diffGeometry(v, refSegs, tolerance);
        if (res.group) {
          diffLayers[v.vid] = res.group;
          res.group.addTo(map);
        }
        if (res.diffCount > 0) {
          anyDiff = true;
        }
        lines.push('<li><span class="geofile-compare-swatch" style="background:' + escapeHtml(v.color || '#3388ff') + '"></span> '
          + escapeHtml(v.label || ('Rév #' + v.vid)) + ' : ' + res.summary + '</li>');
      });
      lines.push('</ul>');
      if (!anyDiff) {
        lines.push('<p><strong>Aucune différence</strong> au-delà de la tolérance.</p>');
      }
      // Masque les couches complètes : seules les différences restent.
      Object.keys(layers).forEach(function (vid) {
        map.removeLayer(layers[vid]);
      });
      setResult(lines.join(''));
      fitLayers(diffLayers, map);
    }

    function setResult(html) {
      if (resultBox) {
        resultBox.innerHTML = html;
      }
    }

    function escapeHtml(s) {
      return String(s)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
    }

    // ---- Géométrie : distances et différences (vanilla JS, EPSG:4326) ----
    function haversineMeters(a, b) {
      var R = 6371000;
      var toRad = Math.PI / 180;
      var dLat = (b[1] - a[1]) * toRad;
      var dLon = (b[0] - a[0]) * toRad;
      var lat1 = a[1] * toRad;
      var lat2 = b[1] * toRad;
      var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
        Math.cos(lat1) * Math.cos(lat2) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
      return 2 * R * Math.asin(Math.sqrt(h));
    }

    // Distance point -> segment (approximation équirectangulaire, en mètres).
    function distPointSeg(p, a, b) {
      var meanLat = (p[1] + a[1] + b[1]) / 3 * Math.PI / 180;
      var kx = 111320 * Math.cos(meanLat);
      var ky = 110540;
      var px = p[0] * kx, py = p[1] * ky;
      var ax = a[0] * kx, ay = a[1] * ky;
      var bx = b[0] * kx, by = b[1] * ky;
      var dx = bx - ax, dy = by - ay;
      var len2 = dx * dx + dy * dy;
      var t = len2 > 0 ? ((px - ax) * dx + (py - ay) * dy) / len2 : 0;
      t = Math.max(0, Math.min(1, t));
      var cx = ax + t * dx, cy = ay + t * dy;
      return Math.sqrt((px - cx) * (px - cx) + (py - cy) * (py - cy));
    }

    // Lignes (suites de positions [lng,lat]) d'un GeoJSON.
    function collectLines(geojson) {
      var out = [];
      if (!geojson) {
        return out;
      }
      var type = geojson.type;
      var coords = geojson.coordinates;
      if (!coords) {
        if (type === 'GeometryCollection' && geojson.geometries) {
          geojson.geometries.forEach(function (g) {
            out = out.concat(collectLines(g));
          });
        }
        else if (type === 'Feature' && geojson.geometry) {
          out = out.concat(collectLines(geojson.geometry));
        }
        else if (type === 'FeatureCollection' && geojson.features) {
          geojson.features.forEach(function (f) {
            out = out.concat(collectLines(f));
          });
        }
        return out;
      }
      if (type === 'LineString') {
        out.push(coords);
      }
      else if (type === 'MultiLineString' || type === 'Polygon') {
        coords.forEach(function (line) { out.push(line); });
      }
      else if (type === 'MultiPolygon') {
        coords.forEach(function (poly) {
          poly.forEach(function (line) { out.push(line); });
        });
      }
      return out;
    }

    function collectPoints(geojson) {
      var out = [];
      if (!geojson || !geojson.coordinates) {
        return out;
      }
      if (geojson.type === 'Point') {
        out.push(geojson.coordinates);
      }
      else if (geojson.type === 'MultiPoint') {
        geojson.coordinates.forEach(function (p) { out.push(p); });
      }
      return out;
    }

    function collectSegments(geojson) {
      var segs = [];
      collectLines(geojson).forEach(function (line) {
        for (var i = 0; i + 1 < line.length; i++) {
          segs.push([line[i], line[i + 1]]);
        }
      });
      return segs;
    }

    function bboxEdges(bbox) {
      if (!bbox || bbox.length !== 4) {
        return [];
      }
      var sw = [bbox[0], bbox[1]], se = [bbox[2], bbox[1]];
      var ne = [bbox[2], bbox[3]], nw = [bbox[0], bbox[3]];
      return [[sw, se], [se, ne], [ne, nw], [nw, sw]];
    }

    function minDistToSegs(p, segs) {
      var best = Infinity;
      for (var i = 0; i < segs.length; i++) {
        var d = distPointSeg(p, segs[i][0], segs[i][1]);
        if (d < best) {
          best = d;
        }
        if (best === 0) {
          return 0;
        }
      }
      return best;
    }

    function toLatLng(p) {
      return [p[1], p[0]];
    }

    function referenceSegments(ref) {
      if (ref.geojson && ref.geojson.type) {
        var segs = collectSegments(ref.geojson);
        if (segs.length) {
          return segs;
        }
      }
      return bboxEdges(ref.bbox);
    }

    // Différences d'une version vs segments de référence : groupe Leaflet
    // des parties au-delà de la tolérance + résumé textuel.
    function diffGeometry(v, refSegs, tolerance) {
      var color = v.color || '#3388ff';
      var label = String(v.label || ('Rév #' + v.vid));
      var group = L.layerGroup();
      var total = 0, diff = 0;
      var hasGeom = !!(v.geojson && v.geojson.type);

      if (hasGeom && refSegs.length) {
        collectLines(v.geojson).forEach(function (line) {
          if (line.length < 2) {
            return;
          }
          total += line.length;
          var flags = line.map(function (p) {
            return minDistToSegs(p, refSegs) > tolerance;
          });
          var runs = [];
          var start = -1;
          for (var i = 0; i < flags.length; i++) {
            if (flags[i] && start === -1) {
              start = i;
            }
            if ((!flags[i] || i === flags.length - 1) && start !== -1) {
              var end = flags[i] ? i : i - 1;
              runs.push([Math.max(0, start - 1), Math.min(line.length - 1, end + 1)]);
              start = -1;
            }
          }
          runs.forEach(function (run) {
            var coords = [];
            for (var j = run[0]; j <= run[1]; j++) {
              coords.push(toLatLng(line[j]));
            }
            if (coords.length >= 2) {
              L.polyline(coords, { color: color, weight: 9, opacity: 0.9 }).addTo(group);
            }
            else if (coords.length === 1) {
              L.circleMarker(coords[0], { radius: 9, color: color, weight: 4 }).addTo(group);
            }
          });
          flags.forEach(function (f) { if (f) { diff++; } });
        });
        collectPoints(v.geojson).forEach(function (p) {
          total++;
          if (minDistToSegs(p, refSegs) > tolerance || !refSegs.length) {
            diff++;
            L.circleMarker(toLatLng(p), { radius: 9, color: color, weight: 4 }).addTo(group);
          }
        });
      }
      else {
        // Version sans géométrie complète (bbox uniquement) : compare les
        // rectangles coins à coins.
        return diffBboxOnly(v, tolerance, color, label, group);
      }

      var summary;
      if (total === 0) {
        summary = 'géométrie vide.';
      }
      else if (diff === 0) {
        summary = 'identique (0 sommet sur ' + total + ' au-delà de ' + tolerance + ' m).';
      }
      else {
        var pct = Math.round(diff / total * 100);
        summary = '<strong>' + diff + ' sommet' + (diff > 1 ? 's' : '') + ' sur ' + total + ' (' + pct + ' %)</strong> au-delà de ' + tolerance + ' m.';
      }
      return { group: group, diffCount: diff, summary: summary };
    }

    function diffBboxOnly(v, tolerance, color, label, group) {
      var bbox = v.bbox || null;
      var ok = bbox && bbox.length === 4;
      var bounds = ok ? L.latLngBounds([bbox[1], bbox[0]], [bbox[3], bbox[2]]) : null;
      if (bounds && bounds.isValid()) {
        L.rectangle(bounds, { color: color, weight: 4, dashArray: '6 4' }).addTo(group);
      }
      return {
        group: group,
        diffCount: ok ? 1 : 0,
        summary: ok ? 'géométrie complète non embarquée : rectangle de bbox affiché.' : 'pas de géométrie affichable.'
      };
    }

    function fitLayers(layerMap, theMap) {
      var bounds = null;
      Object.keys(layerMap).forEach(function (vid) {
        if (!theMap.hasLayer(layerMap[vid])) {
          return;
        }
        var b = layerMap[vid].getBounds();
        if (b && b.isValid()) {
          bounds = bounds
            ? bounds.extend(b)
            : L.latLngBounds(b.getSouthWest(), b.getNorthEast());
        }
      });
      if (bounds) {
        theMap.fitBounds(bounds);
      }
    }

    function buildLayer(v) {
      var label = String(v.label || ('Rév #' + v.vid));
      if (v.geojson && v.geojson.type) {
        try {
          var gj = L.geoJSON(v.geojson, {
            style: function () { return { color: v.color || '#3388ff', weight: 5 }; },
            pointToLayer: function (f, latlng) {
              return L.circleMarker(latlng, { radius: 6, color: v.color || '#3388ff', weight: 3 });
            },
            onEachFeature: function (f, sub) {
              sub.bindTooltip(label, { sticky: true });
            }
          });
          var b = gj.getBounds();
          if (b && b.isValid()) {
            return gj;
          }
        }
        catch (e) {
          // Retombe sur le rectangle de bbox ci-dessous.
        }
      }
      var bbox = v.bbox || null;
      if (bbox && bbox.length === 4) {
        var bounds = L.latLngBounds([bbox[1], bbox[0]], [bbox[3], bbox[2]]);
        if (bounds.isValid()) {
          var rect = L.rectangle(bounds, { color: v.color || '#3388ff', weight: 3, dashArray: '6 4' });
          rect.bindTooltip(label + ' (bbox)', { sticky: true });
          return rect;
        }
      }
      return null;
    }
  }

})(Drupal, drupalSettings, once);
