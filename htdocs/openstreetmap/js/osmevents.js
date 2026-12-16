/* This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/*
 * Map of the events and interventions (maps_events.php), with the items of other modules: one color per assignee,
 * the hour in each marker, the route of the day of each assignee, and the assignment of the items to an employee
 * (selection on the map, nearest employees on the same days, or groups of nearby visits proposed by "Suggest").
 * Needs Leaflet, Leaflet.markercluster and js/osmmarkers.js (OsmMapTools).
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

	function km(a, b) {
		var r = Math.PI / 180, dlat = (b.lat - a.lat) * r, dlon = (b.lon - a.lon) * r;
		var h = Math.sin(dlat / 2) * Math.sin(dlat / 2) + Math.cos(a.lat * r) * Math.cos(b.lat * r) * Math.sin(dlon / 2) * Math.sin(dlon / 2);
		return 2 * 6371 * Math.asin(Math.min(1, Math.sqrt(h)));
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
		var colors = {}, names = {}, checked = {}, showLines = true;
		cfg.assignees.forEach(function(a) { colors[a.key] = a.color; names[a.key] = a.name; checked[a.key] = true; });
		checked[NONE] = true;
		var markers = [], selected = {}, picking = false, panelopen = !window.matchMedia("(max-width: 700px)").matches;
		box.osmMarkers = markers;
		box.osmGroup = group;
		box.osmSelected = selected;
		box.osmSuggest = function() { return suggest ? suggest.groups : null; };

		/* ---------- Markers ---------- */

		function colorOf(key) {
			if (colors[key]) {
				return colors[key];
			}
			var other = (cfg.others || []).filter(function(o) { return o.key === key; })[0];
			return (other && other.color) ? other.color : "#6b7280";
		}
		function nameOf(key) {
			if (names[key]) {
				return names[key];
			}
			var other = (cfg.others || []).filter(function(o) { return o.key === key; })[0];
			if (other) {
				return other.name;
			}
			var found = key;
			Object.keys(cfg.choices || {}).forEach(function(g) {
				if (cfg.choices[g][key]) {
					found = cfg.choices[g][key];
				}
			});
			return found;
		}

		function icon(item) {
			var color = item.assignees.length ? colorOf(item.assignees[0]) : "#6b7280";
			var css = "osm-evt" + (item.done ? " osm-evt-done" : "") + (item.assignees.length ? "" : " osm-evt-none") + (selected[item.key] ? " osm-evt-selected" : "");
			var html = "<div class=\"" + css + "\" style=\"background: " + color + "\"><span class=\"fa " + item.icon + "\"></span>" + (item.tag ? " " + item.tag.replace(/[<>&"]/g, "") : "") + (item.assignees.length ? "" : " ?") + "</div>";
			return L.divIcon({className: "osm-evt-icon", html: html, iconSize: null, iconAnchor: [0, 0]});
		}
		function visible(item) {
			return item.assignees.length ? item.assignees.some(function(a) { return checked[a]; }) : checked[NONE];
		}
		function addMarker(item) {
			var m = L.marker([item.place.lat, item.place.lon], {icon: icon(item)});
			m.osmPopup = item.popup;	/* Escaped by the server */
			if (!picking) {
				m.bindPopup(item.popup);
			}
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

		/* Markers of the assignees checked, and the line of the day of each one, in the order of the hours */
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

		/* ---------- Legend: one line per assignee, the items not assigned, the lines of the days ---------- */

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

		/* ---------- Assignment: selection, nearest employees, assign ---------- */

		var panel = document.getElementById("osm_assign");
		var message = "", messagecss = "", choice = "";

		function selectedItems() {
			return cfg.items.filter(function(i) { return selected[i.key]; });
		}
		function setSelected(item, on) {
			if (on) {
				selected[item.key] = true;
			} else {
				delete selected[item.key];
			}
			markers.forEach(function(m) {
				if (m.osmItem === item) {
					m.setIcon(icon(item));
				}
			});
		}
		function setPicking(on) {
			picking = on;
			map.closePopup();
			markers.forEach(function(m) {
				if (on) {
					m.unbindPopup();
				} else if (!m.getPopup()) {
					m.bindPopup(m.osmPopup);
				}
			});
			map.getContainer().classList.toggle("osm-route-picking-map", on);
			render();
		}
		group.on("click", function(e) {
			if (picking && e.layer && e.layer.osmItem) {
				setSelected(e.layer.osmItem, !selected[e.layer.osmItem.key]);
				render();
			}
		});

		/* Who may be proposed: the choices of the list (active users, employees of the modules) */
		var choosable = {};
		Object.keys(cfg.choices || {}).forEach(function(g) {
			Object.keys(cfg.choices[g]).forEach(function(k) { choosable[k] = true; });
		});
		var bases = {};
		(cfg.others || []).forEach(function(o) {
			if (o.lat !== null && o.lon !== null) {
				bases[o.key] = {lat: o.lat, lon: o.lon};
			}
		});

		/* Employees near some items: distance to their closest located item on the same days (or to their base given
		 * by their module), with the number of their items on these days. plan: items proposed to each one meanwhile
		 * (they count as their items). usersonly: events and interventions are assigned only to users. */
		function candidates(sel, plan, usersonly) {
			sel = sel.filter(function(i) { return i.place.state === "ok"; });
			if (!sel.length) {
				return [];
			}
			var days = {}, insel = {};
			sel.forEach(function(i) { days[i.day] = true; insel[i.key] = true; });
			var keys = {};
			Object.keys(names).concat(Object.keys(bases), Object.keys(plan)).forEach(function(k) { keys[k] = true; });
			var list = [];
			Object.keys(keys).forEach(function(key) {
				if ((usersonly && key.indexOf("user-") !== 0) || (cfg.canassign && !choosable[key])) {
					return;
				}
				var points = [], load = 0;
				cfg.items.forEach(function(i) {
					var mine = i.assignees.indexOf(key) >= 0 || (plan[key] && plan[key].indexOf(i) >= 0);
					if (mine && days[i.day] && !insel[i.key]) {
						load++;
						if (i.place.state === "ok") {
							points.push(i.place);
						}
					}
				});
				if (bases[key]) {
					points.push(bases[key]);
				}
				if (!points.length) {
					return;
				}
				var best = Infinity;
				sel.forEach(function(s) {
					points.forEach(function(p) { best = Math.min(best, km(s.place, p)); });
				});
				list.push({key: key, km: best, load: load});
			});
			return rank(list);
		}

		/* Nearest and least loaded: among the employees at most "radius" km farther than the nearest one, the one with
		 * the fewest items first (then the nearest); the others after, nearest first */
		function rank(list) {
			if (!list.length) {
				return list;
			}
			var band = Math.min.apply(null, list.map(function(c) { return c.km; })) + radius;
			return list.sort(function(a, b) {
				var na = a.km <= band, nb = b.km <= band;
				if (na !== nb) {
					return na ? -1 : 1;
				}
				return na ? (a.load - b.load || a.km - b.km) : (a.km - b.km || a.load - b.load);
			});
		}

		function nearest() {
			var sel = selectedItems();
			var usersonly = sel.some(function(i) { return i.type === "event" || i.type === "intervention"; });
			return candidates(sel, {}, usersonly).slice(0, 5);
		}

		function post(keys, assignee) {
			var body = new FormData();
			body.append("action", "assign");
			body.append("assignee", assignee);
			body.append("token", cfg.token);
			keys.forEach(function(k) { body.append("items[]", k); });
			return fetch(cfg.eventsurl, {method: "POST", body: body, credentials: "same-origin", headers: {"Accept": "application/json"}})
				.then(function(r) { return r.json(); })
				.catch(function() { return {errors: [txt.unavailable2]}; })
				.then(function(data) {
					data.assigned = data.assigned || [];
					data.errors = data.errors || [];
					return data;
				});
		}

		function assign() {
			var keys = selectedItems().filter(function(i) { return i.assignable; }).map(function(i) { return i.key; });
			if (!choice) {
				message = txt.noassignee;
				messagecss = "error";
				render();
				return;
			}
			if (!keys.length) {
				message = txt.notassignable;
				messagecss = "error";
				render();
				return;
			}
			panel.classList.add("osm-route-busy");
			post(keys, choice).then(function(data) {
				panel.classList.remove("osm-route-busy");
				var done = data.assigned.length;
				message = (done ? txt.done.replace("__N__", done) : "") + (data.errors.length ? (done ? " - " : "") + data.errors.join(" ") : "");
				messagecss = data.errors.length ? "error" : "";
				render();
				if (done) {
					setTimeout(function() { window.location.reload(); }, 900);
				}
			});
		}

		/* ---------- Suggestion: the visits not assigned, grouped by day and distance, each group to an employee ---------- */

		var radius = cfg.groupkm || 5, suggest = null, changed = false;
		try {
			var stored = parseFloat(window.localStorage.getItem("osm_events_groupkm"));
			if (stored >= 0.5 && stored <= 50) {
				radius = stored;
			}
		} catch (e) {
			/* Storage not available */
		}
		var suggestLayer = L.layerGroup().addTo(map);

		/* Groups of one day: the visit with the most visits within the radius, with these visits; then again with the
		 * others. Each visit of a group is at most "radius" km from the first one. */
		function makeGroups() {
			var days = {};
			cfg.items.forEach(function(i) {
				if (!i.assignees.length && i.assignable && !i.done && i.place.state === "ok" && visible(i)) {
					(days[i.day] = days[i.day] || []).push(i);
				}
			});
			var groups = [];
			Object.keys(days).sort().forEach(function(day) {
				var rest = days[day].slice();
				while (rest.length) {
					var seed = null, most = -1;
					rest.forEach(function(i) {
						var n = rest.filter(function(j) { return km(i.place, j.place) <= radius; }).length;
						if (n > most || (n === most && i.start < seed.start)) {
							most = n;
							seed = i;
						}
					});
					var members = rest.filter(function(j) { return km(seed.place, j.place) <= radius; });
					rest = rest.filter(function(j) { return members.indexOf(j) < 0; });
					members.sort(function(a, b) { return a.start - b.start || (a.key < b.key ? -1 : 1); });
					var span = 0;
					members.forEach(function(a) { span = Math.max(span, km(seed.place, a.place)); });
					groups.push({day: day, items: members, seed: seed, span: span, assignee: "", status: "", message: ""});
				}
			});
			/* Proposals: the biggest groups first; what is proposed counts in the load of the employee */
			var plan = {};
			groups.slice().sort(function(a, b) { return b.items.length - a.items.length; }).forEach(function(g) {
				var usersonly = g.items.some(function(i) { return i.type === "event" || i.type === "intervention"; });
				var c = candidates(g.items, plan, usersonly)[0];
				if (c) {
					g.assignee = c.key;
					g.km = c.km;
					g.load = c.load;
					plan[c.key] = (plan[c.key] || []).concat(g.items);
				}
			});
			return groups;
		}

		function drawGroups() {
			suggestLayer.clearLayers();
			if (!suggest) {
				return;
			}
			suggest.groups.forEach(function(g, n) {
				var color = g.status === "done" ? "#16a34a" : (g.assignee ? colorOf(g.assignee) : "#6b7280");
				var c = L.circle([g.seed.place.lat, g.seed.place.lon], {radius: Math.max(150, g.span * 1000 + 120), color: color, weight: 2, dashArray: g.status === "done" ? null : "5 5", fillOpacity: 0.08});
				c.on("click", function() { focusGroup(n); });
				c.addTo(suggestLayer);
				/* Number of the group, beside the circle (a marker: removed with the layer) */
				var top = L.latLng(g.seed.place.lat, g.seed.place.lon).toBounds(2 * Math.max(150, g.span * 1000 + 120)).getNorthWest();
				L.marker(top, {interactive: false, keyboard: false, zIndexOffset: 1000, icon: L.divIcon({className: "osm-suggest-label", html: "<span style=\"background: " + color + "\">" + (n + 1) + "</span>", iconSize: null, iconAnchor: [0, 0]})}).addTo(suggestLayer);
			});
		}

		function focusGroup(n) {
			var g = suggest.groups[n];
			var side = panel.offsetWidth && panel.offsetWidth < map.getSize().x / 2 ? panel.offsetWidth + 20 : 20;	/* Beside the box */
			map.fitBounds(L.latLngBounds(g.items.map(function(i) { return [i.place.lat, i.place.lon]; })).pad(0.3), {maxZoom: 15, paddingTopLeft: [20, 20], paddingBottomRight: [side, 20]});
			var row = panel.querySelector(".osm-suggest-group[data-group=\"" + n + "\"]");
			if (row && row.scrollIntoView) {
				row.scrollIntoView({block: "nearest"});
			}
		}

		function startSuggest() {
			if (picking) {
				setPicking(false);
			}
			suggest = {groups: makeGroups(), message: "", messagecss: ""};
			drawGroups();
			render();
		}

		function stopSuggest() {
			suggest = null;
			drawGroups();
			if (changed) {
				window.location.reload();
				return;
			}
			render();
		}

		/* Assign a group; the items assigned take their new color at once */
		function assignGroup(g) {
			if (!g.assignee) {
				g.status = "error";
				g.message = txt.noassignee;
				return Promise.resolve(false);
			}
			g.status = "busy";
			render();
			return post(g.items.map(function(i) { return i.key; }), g.assignee).then(function(data) {
				g.items.forEach(function(i) {
					if (data.assigned.indexOf(i.key) >= 0) {
						i.assignees = [g.assignee];
						changed = true;
						markers.forEach(function(m) {
							if (m.osmItem === i) {
								m.setIcon(icon(i));
							}
						});
					}
				});
				var ok = data.assigned.length === g.items.length && !data.errors.length;
				g.status = ok ? "done" : (data.assigned.length ? "partial" : "error");
				g.message = (data.assigned.length ? txt.done.replace("__N__", data.assigned.length) : "") + (data.errors.length ? (data.assigned.length ? " - " : "") + data.errors.join(" ") : "");
				refresh();
				drawGroups();
				render();
				return ok;
			});
		}

		function assignAll() {
			var todo = suggest.groups.filter(function(g) { return g.status !== "done" && g.assignee; });
			if (!todo.length) {
				suggest.message = txt.noassignee;
				suggest.messagecss = "error";
				render();
				return;
			}
			var allok = true;
			panel.classList.add("osm-route-busy");
			todo.reduce(function(chain, g) {
				return chain.then(function() { return assignGroup(g); }).then(function(ok) { allok = allok && ok; });
			}, Promise.resolve()).then(function() {
				panel.classList.remove("osm-route-busy");
				if (allok && suggest.groups.every(function(g) { return g.status === "done"; })) {
					suggest.message = txt.suggestalldone;
					suggest.messagecss = "";
					render();
					setTimeout(function() { window.location.reload(); }, 900);
				} else {
					suggest.message = txt.suggestsomeerror;
					suggest.messagecss = "error";
					render();
				}
			});
		}

		function assigneeSelect(value, onchange, css) {
			var select = el("select", "flat " + css);
			select.appendChild(el("option", "", ""));
			Object.keys(cfg.choices).forEach(function(g) {
				var og = el("optgroup");
				og.label = g;
				Object.keys(cfg.choices[g]).forEach(function(k) {
					var op = el("option", "", cfg.choices[g][k]);
					op.value = k;
					op.selected = (k === value);
					og.appendChild(op);
				});
				select.appendChild(og);
			});
			select.addEventListener("change", function() { onchange(select.value); });
			return select;
		}

		function dayLabel(day) {
			var p = day.split("-");
			var d = new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
			return d.toLocaleDateString(undefined, {weekday: "short", day: "numeric", month: "short"});
		}

		function renderSuggest(body) {
			var head = el("div", "osm-assign-head");
			head.appendChild(el("b", "", txt.suggesttitle + " "));
			head.appendChild(button(txt.suggestclose, stopSuggest, "osm-route-link osm-suggest-close"));
			body.appendChild(head);
			var lab = el("label", "osm-route-option osm-suggest-radius");
			lab.appendChild(el("span", "osm-route-option-label", txt.suggestradius));
			var input = el("input", "flat width50");
			input.type = "number";
			input.min = "0.5";
			input.max = "50";
			input.step = "0.5";
			input.value = String(radius);
			input.addEventListener("change", function() {
				var v = parseFloat(input.value);
				if (v >= 0.5 && v <= 50) {
					radius = v;
					try {
						window.localStorage.setItem("osm_events_groupkm", String(v));
					} catch (e) {
						/* Storage not available */
					}
					startSuggest();
				}
			});
			lab.appendChild(input);
			lab.appendChild(document.createTextNode(" km"));
			body.appendChild(lab);
			body.appendChild(el("div", "osm-route-hint opacitymedium small", txt.suggesthint));
			var groups = suggest.groups;
			if (!groups.length) {
				body.appendChild(el("div", "osm-route-hint", txt.suggestnone));
			} else {
				body.appendChild(button(txt.suggestall.replace("__N__", groups.filter(function(g) { return g.status !== "done"; }).length), assignAll, "osm-btn-primary osm-suggest-all", "fa-check-double"));
			}
			groups.forEach(function(g, n) {
				var box = el("div", "osm-suggest-group osm-suggest-" + (g.status || "todo"));
				box.dataset.group = n;
				var title = el("a", "osm-suggest-title");
				title.href = "#";
				var num = el("span", "osm-suggest-num", String(n + 1));
				num.style.background = g.status === "done" ? "#16a34a" : (g.assignee ? colorOf(g.assignee) : "#6b7280");
				title.appendChild(num);
				title.appendChild(el("b", "", dayLabel(g.day) + " "));
				title.appendChild(el("span", "opacitymedium small", (g.items.length > 1 ? txt.suggestvisits.replace("__N__", g.items.length) : txt.suggestvisit) + (g.items.length > 1 ? " · " + txt.suggestspan.replace("__KM__", g.span.toLocaleString(undefined, {maximumFractionDigits: 1})) : "")));
				title.addEventListener("click", function(e) {
					e.preventDefault();
					focusGroup(n);
				});
				box.appendChild(title);
				var ul = el("ul", "osm-assign-list");
				g.items.forEach(function(i) {
					var li = el("li", "");
					li.appendChild(el("span", "osm-assign-when", (i.tag || i.text) + " "));
					li.appendChild(document.createTextNode(i.name));
					ul.appendChild(li);
				});
				box.appendChild(ul);
				if (g.status === "done") {
					box.appendChild(el("div", "osm-suggest-status", "✓ " + nameOf(g.assignee)));
				} else {
					var line = el("div", "osm-suggest-line");
					line.appendChild(assigneeSelect(g.assignee, function(v) {
						g.assignee = v;
						g.km = undefined;
						drawGroups();
						render();
					}, "osm-suggest-to"));
					line.appendChild(button(txt.button, function() { assignGroup(g); }, "osm-suggest-assign", "fa-user-check"));
					box.appendChild(line);
					if (g.assignee && g.km !== undefined) {
						box.appendChild(el("div", "opacitymedium small osm-suggest-why", txt.nearestitem.replace("__KM__", g.km.toLocaleString(undefined, {maximumFractionDigits: 1})).replace("__N__", g.load)));
					}
					if (!g.assignee) {
						box.appendChild(el("div", "opacitymedium small", txt.suggestnobody));
					}
				}
				if (g.message) {
					box.appendChild(el("div", "small " + (g.status === "done" ? "opacitymedium" : "error"), g.message));
				}
				body.appendChild(box);
			});
			body.appendChild(el("div", "osm-route-message small" + (suggest.messagecss === "error" ? " error" : " opacitymedium"), suggest.message));
		}

		function button(label, onclick, css, icon) {
			var a = el("a", "osm-btn " + (css || ""));
			a.href = "#";
			if (icon) {
				a.appendChild(el("span", "fa " + icon));
			}
			a.appendChild(document.createTextNode(label));
			a.addEventListener("click", function(e) {
				e.preventDefault();
				onclick();
			});
			return a;
		}

		function render() {
			if (!panel || !cfg.canassign) {
				return;
			}
			var sel = selectedItems();
			panel.textContent = "";
			panel.classList.toggle("osm-route-folded", !panelopen);
			var title = el("a", "osm-route-title");
			title.href = "#";
			title.title = panelopen ? txt.fold : txt.unfold;
			title.appendChild(el("span", "fa fa-user-check paddingright"));
			title.appendChild(el("span", "osm-route-title-text", txt.assign));
			if (sel.length) {
				title.appendChild(el("span", "osm-route-summary opacitymedium", " - " + sel.length));
			}
			title.appendChild(el("span", "fa " + (panelopen ? "fa-chevron-up" : "fa-chevron-down") + " osm-route-fold"));
			title.addEventListener("click", function(e) {
				e.preventDefault();
				panelopen = !panelopen;
				if (!panelopen && picking) {
					setPicking(false);
					return;
				}
				render();
			});
			panel.appendChild(title);
			if (!panelopen) {
				return;
			}
			var body = el("div", "osm-route-body");
			panel.appendChild(body);
			if (suggest) {
				renderSuggest(body);
				panel.style.maxHeight = Math.max(160, map.getSize().y - 20) + "px";
				return;
			}
			var tools = el("div", "osm-route-addtools");
			tools.appendChild(button(picking ? txt.pickstop : txt.pick, function() { setPicking(!picking); }, "osm-assign-pick" + (picking ? " osm-route-picking" : ""), "fa-hand-pointer"));
			tools.appendChild(button(txt.unassigned, function() {
				var bounds = map.getBounds();
				markers.forEach(function(m) {
					if (!m.osmItem.assignees.length && m.osmItem.assignable && visible(m.osmItem) && bounds.contains(m.getLatLng())) {
						setSelected(m.osmItem, true);
					}
				});
				render();
			}, "osm-assign-unassigned", "fa-question-circle"));
			tools.appendChild(button(txt.suggest, startSuggest, "osm-assign-suggest", "fa-magic"));
			body.appendChild(tools);
			if (picking) {
				body.appendChild(el("div", "osm-route-pickhint", txt.pickhint));
			}
			if (!sel.length) {
				body.appendChild(el("div", "osm-route-hint opacitymedium", txt.none));
			} else {
				var head = el("div", "osm-assign-head");
				head.appendChild(el("b", "", txt.selected.replace("__N__", sel.length)));
				head.appendChild(document.createTextNode(" "));
				head.appendChild(button(txt.clear, function() {
					sel.forEach(function(i) { setSelected(i, false); });
					render();
				}, "osm-route-link osm-assign-clear"));
				body.appendChild(head);
				var ol = el("ul", "osm-assign-list");
				sel.forEach(function(i) {
					var li = el("li", i.assignable ? "" : "opacitymedium");
					li.appendChild(el("span", "osm-assign-when", i.text + " "));
					li.appendChild(document.createTextNode(i.name));
					if (!i.assignable) {
						li.title = txt.notassignable;
					}
					var x = el("a", "osm-route-btn", "✕");
					x.href = "#";
					x.addEventListener("click", function(e) {
						e.preventDefault();
						setSelected(i, false);
						render();
					});
					li.appendChild(x);
					ol.appendChild(li);
				});
				body.appendChild(ol);
				/* Nearest employees */
				body.appendChild(el("div", "osm-route-option-label", txt.nearest));
				var near = nearest();
				if (!near.length) {
					body.appendChild(el("div", "opacitymedium small", txt.nearestnone));
				}
				near.forEach(function(n) {
					var a = el("a", "osm-assign-near" + (choice === n.key ? " osm-assign-near-on" : ""));
					a.href = "#";
					a.dataset.key = n.key;
					var dot = el("span", "osm-evt-dot");
					dot.style.background = colorOf(n.key);
					a.appendChild(dot);
					a.appendChild(document.createTextNode(nameOf(n.key) + " "));
					a.appendChild(el("span", "opacitymedium small", txt.nearestitem.replace("__KM__", n.km.toLocaleString(undefined, {maximumFractionDigits: 1})).replace("__N__", n.load)));
					a.addEventListener("click", function(e) {
						e.preventDefault();
						choice = n.key;
						render();
					});
					body.appendChild(a);
				});
				/* Who to assign to */
				var lab = el("label", "osm-route-option");
				lab.appendChild(el("span", "osm-route-option-label", txt.to));
				var select = assigneeSelect(choice, function(v) {
					choice = v;
					render();
				}, "osm-assign-to");
				lab.appendChild(select);
				body.appendChild(lab);
				body.appendChild(button(txt.button, assign, "osm-btn-primary osm-assign-button", "fa-user-check"));
			}
			body.appendChild(el("div", "osm-route-message small" + (messagecss === "error" ? " error" : " opacitymedium"), message));
			panel.style.maxHeight = Math.max(160, map.getSize().y - 20) + "px";
		}

		if (cfg.canassign && panel) {
			/* Over the map, at the top right */
			var Control = L.Control.extend({
				options: {position: "topright"},
				onAdd: function() {
					var c = L.DomUtil.create("div", "leaflet-control osm-route-control");
					c.appendChild(panel);
					L.DomEvent.disableClickPropagation(c);
					L.DomEvent.disableScrollPropagation(c);
					return c;
				}
			});
			panel.classList.add("osm-route-overlay");
			new Control().addTo(map);
			render();
		} else if (panel) {
			panel.parentNode.removeChild(panel);
		}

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
			if (place.mode === "thirdparty" || place.mode === "contact") {
				return cfg.geocodeurl + "?" + new URLSearchParams({mode: place.mode, id: place.id}).toString();
			}
			/* Object of another module: address signed by the server */
			var q = new URLSearchParams(place.fields || {});
			q.set("action", "locate");
			q.set("type", place.mode);
			q.set("id", place.id);
			q.set("sign", place.sign || "");
			q.set("token", cfg.token);
			return cfg.eventsurl + "?" + q.toString();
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
