/* This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/*
 * Map of the events and interventions (maps_events.php): one color per user, the hour in each marker, the line of
 * the day of each user. Needs Leaflet, Leaflet.markercluster and js/osmmaptools.js.
 */
(function(window) {
	"use strict";

	var NONE = "__none";	/* Legend key of the items not assigned */

	function el(tag, css, text) {
		var e = document.createElement(tag);
		if (css) {
			e.className = css;
		}
		if (text !== undefined && text !== null) {
			e.textContent = text;
		}
		return e;
	}

	function OsmEventsMap(cfg, tileurl, attribution) {
		var L = window.L, txt = cfg.txt;
		var box = document.getElementById("map");
		var map = L.map(box).setView([cfg.lat, cfg.lon], 7);
		box.osmMap = map;	/* For other scripts of the page */
		L.tileLayer(tileurl, {maxZoom: 19, attribution: attribution}).addTo(map);
		L.control.scale().addTo(map);
		var group = L.markerClusterGroup({maxClusterRadius: 30});
		var lines = L.layerGroup();
		map.addLayer(group);
		map.addLayer(lines);
		var colors = {}, checked = {}, showLines = true;
		cfg.assignees.forEach(function(a) { colors[a.key] = a.color; checked[a.key] = true; });
		checked[NONE] = true;
		var markers = [];
		box.osmMarkers = markers;
		box.osmGroup = group;

		/* ---------- Markers ---------- */

		function colorOf(key) {
			return colors[key] || "#6b7280";
		}

		function icon(item) {
			var color = item.assignees.length ? colorOf(item.assignees[0]) : "#6b7280";
			var css = "osm-evt" + (item.done ? " osm-evt-done" : "") + (item.assignees.length ? "" : " osm-evt-none");
			var html = "<div class=\"" + css + "\" style=\"background: " + color + "\"><span class=\"fa " + item.icon + "\"></span>" + (item.tag ? " " + item.tag.replace(/[<>&"]/g, "") : "") + (item.assignees.length ? "" : " ?") + "</div>";
			return L.divIcon({className: "osm-evt-icon", html: html, iconSize: null, iconAnchor: [0, 0]});
		}
		function visible(item) {
			return item.assignees.length ? item.assignees.some(function(a) { return checked[a]; }) : checked[NONE];
		}
		function addMarker(item) {
			var m = L.marker([item.place.lat, item.place.lon], {icon: icon(item)});
			m.bindPopup(item.popup);	/* Escaped by the server */
			m.osmName = item.name;
			m.osmText = item.text;
			m.osmItem = item;
			markers.push(m);
		}
		cfg.items.forEach(function(item) {
			if (item.place.state === "ok") {
				addMarker(item);
			}
		});

		/* Markers of the users checked, and the line of the day of each one, in the order of the hours */
		function refresh() {
			group.clearLayers();
			group.addLayers(markers.filter(function(m) { return visible(m.osmItem); }));
			lines.clearLayers();
			if (!showLines) {
				return;
			}
			cfg.assignees.forEach(function(a) {
				if (!checked[a.key]) {
					return;
				}
				var days = {};
				markers.forEach(function(m) {
					if (m.osmItem.assignees.indexOf(a.key) >= 0) {
						(days[m.osmItem.day] = days[m.osmItem.day] || []).push(m.osmItem);
					}
				});
				Object.keys(days).forEach(function(day) {
					var list = days[day].sort(function(x, y) { return x.start - y.start; });
					if (list.length > 1) {
						L.polyline(list.map(function(i) { return [i.place.lat, i.place.lon]; }), {color: a.color, weight: 3, opacity: 0.7, dashArray: "6 6", interactive: false}).addTo(lines);
					}
				});
			});
		}

		/* ---------- Legend: one line per user, the items not assigned, the lines of the days ---------- */

		var legend = document.getElementById("osm_events_legend");
		function legendLine(key, color, label, onchange, css) {
			var lab = el("label", "osm-events-user" + (css ? " " + css : ""));
			var cb = el("input");
			cb.type = "checkbox";
			cb.checked = true;
			cb.dataset.user = key;
			cb.addEventListener("change", function() { onchange(cb.checked); });
			lab.appendChild(cb);
			if (color) {
				var dot = el("span", "osm-evt-dot");
				dot.style.background = color;
				lab.appendChild(dot);
			}
			lab.appendChild(document.createTextNode(label));
			legend.appendChild(lab);
		}
		cfg.assignees.forEach(function(a) {
			legendLine(a.key, a.color, a.name + " (" + a.count + ")", function(on) { checked[a.key] = on; refresh(); });
		});
		var nbnone = cfg.items.filter(function(i) { return !i.assignees.length; }).length;
		if (nbnone) {
			legendLine(NONE, "#6b7280", txt.notassigned + " (" + nbnone + ")", function(on) { checked[NONE] = on; refresh(); }, "osm-events-none");
		}
		legendLine("", "", " " + txt.lines, function(on) { showLines = on; refresh(); }, "osm-events-lines");
		refresh();

		new window.OsmMapTools(map, {txt: cfg.tools, locate: true, fullscreen: true, print: true, search: {
			group: group,
			markers: function() { return markers.filter(function(m) { return visible(m.osmItem); }); }
		}});

		/* First view: the markers; without marker, the view of the setup */
		function fit() {
			var shown = markers.filter(function(m) { return visible(m.osmItem); });
			if (shown.length) {
				map.fitBounds(L.featureGroup(shown).getBounds(), {padding: [30, 30], maxZoom: 15});
			} else if (cfg.view.mode !== "all" && cfg.view.bbox) {
				map.fitBounds([[cfg.view.bbox[0], cfg.view.bbox[1]], [cfg.view.bbox[2], cfg.view.bbox[3]]]);
			} else if (cfg.view.mode !== "all") {
				map.setView([cfg.view.lat, cfg.view.lon], cfg.view.zoom);
			}
		}
		fit();


		/* ---------- Places not located yet: located one by one by the server (stored for all the maps) ---------- */

		var todo = [], seen = {};
		cfg.items.forEach(function(item) {
			var k = item.place.mode + "-" + item.place.id;
			if (item.place.state === "pending" && !seen[k]) {
				seen[k] = true;
				todo.push(item.place);
			}
		});
		function cell(key) {
			return document.querySelector("#osm_events_list tr[data-key=\"" + key + "\"] td.osm-evt-place");
		}
		function locateUrl(place) {
			return cfg.geocodeurl + "?" + new URLSearchParams({mode: place.mode, id: place.id}).toString();
		}
		function next() {
			var place = todo.shift();
			if (!place) {
				if (Object.keys(seen).length) {
					fit();
				}
				return;
			}
			fetch(locateUrl(place), {credentials: "same-origin", headers: {"Accept": "application/json"}})
				.then(function(r) { return r.json(); })
				.catch(function() { return {error: "SERVICE_UNAVAILABLE"}; })
				.then(function(data) {
					cfg.items.forEach(function(item) {
						if (item.place.mode !== place.mode || item.place.id !== place.id) {
							return;
						}
						var c = cell(item.key);
						if (data && typeof data.lat === "number" && typeof data.lon === "number") {
							item.place.lat = data.lat;
							item.place.lon = data.lon;
							item.place.state = "ok";
							addMarker(item);
							if (c) {
								c.textContent = txt.onmap;
							}
						} else if (c) {
							c.textContent = "";
							if (data && data.error === "ZERO_RESULTS" && cfg.editurls[place.mode]) {
								var a = el("a", "osm-error-fix", txt.notfound);
								a.href = cfg.editurls[place.mode] + encodeURIComponent(place.id);
								a.target = "_blank";
								a.rel = "noopener";
								c.appendChild(a);
							} else {
								c.appendChild(el("span", "opacitymedium", txt.unavailable));
							}
						}
					});
					refresh();
					setTimeout(next, 200);
				});
		}
		next();
	}

	window.OsmEventsMap = OsmEventsMap;
})(window);
