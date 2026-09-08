/**
 * @file
 * (De)select-all buttons for the "Traces grouped by source file" widget.
 *
 * Each file group (details element) gets "Select all" / "Deselect all"
 * buttons, and the group summary live-counts selected traces. Progressive
 * enhancement: without JS, the per-trace checkboxes keep working as-is.
 */
(function (Drupal, once) {
  'use strict';

  /**
   * Refreshes the "selected/total" counter of one file group.
   *
   * @param {HTMLElement} details
   *   The file group details element.
   */
  function updateCounter(details) {
    var boxes = details.querySelectorAll('input[type="checkbox"]');
    var checked = 0;
    boxes.forEach(function (box) {
      if (box.checked) {
        checked++;
      }
    });
    var summary = details.querySelector(':scope > summary');
    if (summary) {
      summary.textContent = Drupal.t('@file — @selected/@total sélectionnées', {
        '@file': details.getAttribute('data-filename') || '',
        '@selected': checked,
        '@total': boxes.length,
      });
    }
  }

  /**
   * Sets every checkbox of one file group.
   *
   * @param {HTMLElement} details
   *   The file group details element.
   * @param {boolean} checked
   *   TRUE to select all, FALSE to deselect all.
   */
  function setAll(details, checked) {
    details.querySelectorAll('input[type="checkbox"]').forEach(function (box) {
      box.checked = checked;
    });
    updateCounter(details);
  }

  Drupal.behaviors.geofileTracesByFile = {
    attach: function (context) {
      once('geofile-traces-by-file', '.geofile-traces-by-file details', context).forEach(function (details) {
        // Toolbar with (de)select-all buttons, inserted at the top of the
        // group content (visible once the group is opened).
        var toolbar = document.createElement('div');
        toolbar.setAttribute('class', 'geofile-traces-bulk');

        var selectAll = document.createElement('button');
        selectAll.setAttribute('type', 'button');
        selectAll.setAttribute('class', 'button button--small');
        selectAll.textContent = Drupal.t('Tout cocher');
        selectAll.addEventListener('click', function () {
          setAll(details, true);
        });

        var deselectAll = document.createElement('button');
        deselectAll.setAttribute('type', 'button');
        deselectAll.setAttribute('class', 'button button--small');
        deselectAll.textContent = Drupal.t('Tout décocher');
        deselectAll.addEventListener('click', function () {
          setAll(details, false);
        });

        toolbar.appendChild(selectAll);
        toolbar.appendChild(document.createTextNode(' '));
        toolbar.appendChild(deselectAll);
        var summary = details.querySelector(':scope > summary');
        if (summary) {
          details.insertBefore(toolbar, summary.nextSibling);
        }
        else {
          details.insertBefore(toolbar, details.firstChild);
        }

        // Live counter whenever a trace checkbox changes.
        details.addEventListener('change', function (event) {
          if (event.target && event.target.matches('input[type="checkbox"]')) {
            updateCounter(details);
          }
        });
        updateCounter(details);
      });
    },
  };
})(Drupal, once);
