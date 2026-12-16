---
title: "BERTA's KMZ hide every placemark, and Leaflet drops a new view during a zoom animation"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 9, tokens: 116026 }
id: l-5efa21a4
scope: repo
status: active
src: agent
touches:
  - public/js/sensors.js
  - docs/BERTA-INTERFACE.md
---

## Watch out
- Every Placemark in BERTA's KMZ has <visibility>0 (Google Earth opens them unticked). Filtering by togeojson's
  visibility property drops everything. A multi-radar KMZ also holds the same coverage several times in folders
  (monoradar, unica, multiradar-directa, multiradar-inversa, multiradar-union); the result is multiradar-union.
  The preview draws that folder if present, everything otherwise.
- Leaflet 1.9 ignores setView/fitBounds while a zoom animation runs (_tryAnimatedZoom returns true when
  _animatingZoom): the first fit of the sensor map at page load was still animating when a preview asked to fit,
  so the map stayed zoomed out. The sensor fit is no longer animated, and the preview waits for zoomend if needed.
  It looked like an off-screen animation problem first; logging getBoundsZoom against getZoom showed the call
  was simply dropped.
- Browser tests that wait for a state text ("Cancelado", "Terminado") match older jobs in the list and pass too
  early; scope them to the job's own item, and wait for the DELETE response before closing the browser.

In the code: public/js/preview.js (keepResultFolder, show), public/js/sensors.js (#drawMarkers), docs/BERTA-INTERFACE.md
§4 "Inside a KMZ".
