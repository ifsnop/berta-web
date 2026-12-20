---
title: "A map marker hidden by a filter must be removed through its layer group, or it never comes back"
author: Diego
date: 2026-12-20
branch: master
cost: { minutes: 10, tokens: 132491 }
id: l-1f0bdb9f
scope: repo
status: active
src: agent
touches:
  - public/js/sensors.js
  - public/js/app.js
  - public/js/preview.js
---

## Decided
- The sensor list and the sensor map are two tabs of the same card, under shared filters (the owner wanted a bigger map). The search text now applies to the map too: with the map alone on screen, a box that did nothing there would look broken.
- No filter or search text hides a ticked sensor, in the list or on the map (owner's decision, 2026-12-20).
- "Delete the KMZ" in the preview means taking it off the map; the job's file is never touched.
## Watch out
- Leaflet's marker.remove() takes the marker off the map but leaves it in its LayerGroup, so hasLayer() stays true and a filter that hid it never showed it again. Add and remove through the group. A count of sensors looked right all along; only looking at the map showed it.
- Tabs nested inside a page tab must be kept out of the code that writes the tab into the address.
- In the code: public/js/sensors.js (#showMarkers, #passes, #setUpTabs), public/js/app.js (setUpTabs), public/js/preview.js (clear).
