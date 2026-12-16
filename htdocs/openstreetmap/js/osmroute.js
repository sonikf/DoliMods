/* Module OpenStreetMap: route with several stops on the map of all objects (panel over the map).
 * Needs js/osmmarkers.js. The route is kept in the browser; the routing server is called through ajax/route.php. */
(function(window) {
	"use strict";

	var STORE = "osm_route";
	var current = null;	/* Route of the page, when the page has the panel */
	var getPosition = window.OsmDirections.getPosition, coord = window.OsmDirections.coord, openLater = window.OsmDirections.openLater;

	function isPoint(p) {
		return !!p && p.lat !== null && p.lon !== null && p.lat !== undefined && p.lon !== undefined && isFinite(p.lat) && isFinite(p.lon);
	}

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

	function isIOS() {
		return /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
	}

	/* Link that opens the navigation app of the phone to a place */
	function navigationUrl(p, name) {
		if (isIOS()) {
			return "https://maps.apple.com/?daddr=" + coord(p) + "&dirflg=d";
		}
		return "geo:" + coord(p) + "?q=" + coord(p) + "(" + encodeURIComponent(name || "") + ")";
	}

	/* Decode a line "encoded polyline" (precision 5, format of OSRM) into [[lat, lon], ...] */
	function decodePolyline(str) {
		var points = [], index = 0, lat = 0, lon = 0, len = (str || "").length;
		while (index < len) {
			var values = [0, 0];
			for (var k = 0; k < 2; k++) {
				var shift = 0, result = 0, b;
				do {
					if (index >= len) {
						return points;
					}
					b = str.charCodeAt(index++) - 63;
					result |= (b & 0x1f) << shift;
					shift += 5;
				} while (b >= 0x20);
				values[k] = (result & 1) ? ~(result >> 1) : (result >> 1);
			}
			lat += values[0];
			lon += values[1];
			points.push([lat / 1e5, lon / 1e5]);
		}
		return points;
	}

	function fmtDistance(m) {
		if (m === null || m === undefined || !isFinite(m)) {
			return "";
		}
		if (m < 1000) {
			return Math.round(m) + " m";
		}
		return (m / 1000).toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1}) + " km";
	}

	function fmtDuration(s) {
		if (s === null || s === undefined || !isFinite(s)) {
			return "";
		}
		var min = Math.round(s / 60);
		return min >= 60 ? Math.floor(min / 60) + " h " + ("0" + (min % 60)).slice(-2) : min + " min";
	}

	function xml(s) {
		return String(s === undefined || s === null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
	}

	/* ---------- State of the route, kept in the browser between pages ---------- */

	function cleanStop(s) {
		if (!s || typeof s.key !== "string" || !s.key || !isPoint(s)) {
			return null;
		}
		return {
			key: s.key,
			type: typeof s.type === "string" ? s.type : (s.key.split("-")[0] || "address"),
			id: parseInt(s.id || s.key.split("-")[1], 10) || 0,
			name: String(s.name || ""),
			address: String(s.address || ""),
			lat: Number(s.lat),
			lon: Number(s.lon)
		};
	}

	function cleanPlace(p, types, def) {
		var type = (p && types.indexOf(p.type) >= 0) ? p.type : def;
		var place = {type: type, label: (p && p.label) ? String(p.label) : ""};
		place.lat = (p && isPoint(p)) ? Number(p.lat) : null;
		place.lon = (p && isPoint(p)) ? Number(p.lon) : null;
		return place;
	}

	function emptyState(defstart) {
		return {stops: [], start: {type: defstart, label: "", lat: null, lon: null}, end: {type: "last", label: "", lat: null, lon: null}, routeid: 0, label: "", shared: 0, canwrite: 1, result: null};
	}

	/* State kept in the browser */
	function loadState(defstart) {
		var state = emptyState(defstart);
		var saved = null;
		try {
			saved = JSON.parse(window.localStorage.getItem(STORE) || "null");
		} catch (e) {
			saved = null;
		}
		if (saved && Array.isArray(saved.stops)) {
			state.stops = saved.stops.map(cleanStop).filter(function(s) { return s; });
			state.start = cleanPlace(saved.start, ["company", "device", "address"], defstart);
			state.end = cleanPlace(saved.end, ["last", "start", "address"], "last");
			state.routeid = parseInt(saved.routeid, 10) || 0;
			state.label = String(saved.label || "");
			state.shared = saved.shared ? 1 : 0;
			state.canwrite = saved.canwrite === 0 ? 0 : 1;
			state.result = (saved.result && typeof saved.result === "object") ? saved.result : null;
		}
		return state;
	}

	function storeState(state) {
		try {
			window.localStorage.setItem(STORE, JSON.stringify(state));
		} catch (e) {
			/* No storage: the route lives only while the page is open */
		}
	}

	/* State of a route saved in Dolibarr (see OpenStreetMapRoute::toArray()) */
	function stateFromSaved(saved, defstart) {
		var state = emptyState(defstart);
		state.stops = (saved.stops || []).map(cleanStop).filter(function(s) { return s; });
		state.start = cleanPlace(saved.start, ["company", "device", "address"], defstart);
		state.end = cleanPlace(saved.end, ["last", "start", "address"], "last");
		state.routeid = parseInt(saved.id, 10) || 0;
		state.label = String(saved.label || "");
		state.shared = saved.shared ? 1 : 0;
		state.canwrite = saved.canwrite ? 1 : 0;
		state.result = (saved.result && typeof saved.result === "object") ? saved.result : null;
		return state;
	}

	function stopFromLink(a) {
		return cleanStop({
			key: a.getAttribute("data-key"),
			type: a.getAttribute("data-type"),
			id: a.getAttribute("data-id"),
			name: a.getAttribute("data-name"),
			address: a.getAttribute("data-address"),
			lat: parseFloat(a.getAttribute("data-lat")),
			lon: parseFloat(a.getAttribute("data-lon"))
		});
	}

	/* Links "Add to the route": without the panel (map of a card), the stop is kept in the browser and the link leads
	 * to the map with the route */
	document.addEventListener("click", function(e) {
		var a = e.target && e.target.closest ? e.target.closest("a.osm-route-add") : null;
		if (!a) {
			return;
		}
		e.preventDefault();
		var stop = stopFromLink(a);
		if (!stop) {
			return;
		}
		if (current) {
			current.add(stop);
			a.textContent = a.getAttribute("data-added") || a.textContent;
			a.classList.add("osm-route-added");
			return;
		}
		var state = loadState(a.getAttribute("data-start") || "company");
		if (!state.stops.some(function(s) { return s.key === stop.key; })) {
			state.stops.push(stop);
			state.result = null;
			storeState(state);
		}
		a.classList.remove("osm-route-add");
		a.classList.add("osm-route-added");
		if (a.getAttribute("data-mapurl")) {
			a.href = a.getAttribute("data-mapurl") + "&route=last";
			a.removeAttribute("target");
			a.textContent = (a.getAttribute("data-added") || "") + " - " + (a.getAttribute("data-open") || "");
		}
	});

	/* ---------- Panel of the route (map of all objects) ---------- */

	/* cfg: see openstreetmap_route_jsconfig(). options: map (Leaflet map), visible (function returning the stops of the
	 * markers shown), setPicking (function(on) of the page: markers without popup while picking) */
	function Route(cfg, panelid, options) {
		options = options || {};
		this.cfg = cfg;
		this.txt = cfg.txt;
		this.panel = document.getElementById(panelid);
		this.map = options.map || null;
		this.visible = options.visible || null;
		this.setPicking = options.setPicking || null;
		this.picking = false;
		/* The panel opens empty; the last route of the browser is offered ("Continue"), or shown at once with route=last.
		 * A saved route is shown with route=id. */
		var last = loadState(cfg.start);
		this.last = last.stops.length ? last : null;
		this.state = emptyState(cfg.start);
		if (cfg.route && typeof cfg.route === "object") {
			this.state = stateFromSaved(cfg.route, cfg.start);
			this.last = null;
			storeState(this.state);
		} else if (cfg.resume && this.last) {
			this.state = this.last;
			this.last = null;
		}
		this.message = "";
		this.messagecss = "";
		this.parts = [];
		this.busy = false;
		this.search = {target: "stop", items: [], active: -1, timer: null, seq: 0, q: "", info: ""};
		this.layer = (this.map && window.L) ? window.L.layerGroup().addTo(this.map) : null;
		current = this;
		var self = this;
		this.overlay();
		document.addEventListener("click", function(e) {
			/* A click outside a list of choices closes it */
			if (!(e.target && e.target.closest && e.target.closest(".osm-route-menu"))) {
				closeMenus();
			}
		});
		window.addEventListener("scroll", placeMenus, true);
		window.addEventListener("resize", placeMenus);
		if (this.map && this.visible) {
			/* Number of markers that "Add the markers shown" would add, kept up to date */
			this.map.on("moveend", function() { self.refreshVisible(); });
			document.addEventListener("change", function(e) {
				if (e.target && e.target.closest && e.target.closest(".osm-legend")) {
					self.refreshVisible();
				}
			});
		}
		this.render();
		this.draw(!!cfg.route || (!!cfg.resume && this.state.stops.length > 0));
	}

	/* Keep the route in the browser; an empty route does not replace the last one (it stays offered) */
	Route.prototype.save = function() {
		if (this.state.stops.length) {
			storeState(this.state);
			this.last = null;
		}
	};

	/* Empty the panel and forget the route kept in the browser */
	Route.prototype.clear = function() {
		this.state = emptyState(this.cfg.start);
		this.last = null;
		try {
			window.localStorage.removeItem(STORE);
		} catch (e) {
			/* Ignore */
		}
		this.changed();
	};

	/* Delete the saved route shown in the panel (author or administrator), then empty the panel */
	Route.prototype.remove = function() {
		var self = this, txt = this.txt, id = this.state.routeid;
		if (!id || !this.state.canwrite || !window.confirm(txt.confirmdelete.replace("__NAME__", this.state.label))) {
			return;
		}
		this.setBusy(true);
		this.request("POST", {action: "delete", id: id}, function(data) {
			self.setBusy(false);
			if (data.error) {
				self.say(data.message || txt.unavailable, "error");
				return;
			}
			self.clear();
			self.say(txt.deleted);
		});
	};

	Route.prototype.add = function(stop) {
		stop = cleanStop(stop);
		if (!stop) {
			return false;
		}
		if (this.state.stops.some(function(s) { return s.key === stop.key; })) {
			return false;
		}
		if (this.state.stops.length + 2 >= this.cfg.maxplaces) {
			this.say(this.txt.toomany, "error");
			return false;
		}
		this.state.stops.push(stop);
		this.changed();
		return true;
	};

	Route.prototype.changed = function() {
		this.state.result = null;
		this.parts = [];
		this.message = "";
		this.save();
		this.render();
		this.draw(false);
	};

	Route.prototype.say = function(message, css) {
		this.message = message || "";
		this.messagecss = css || "";
		var m = this.panel ? this.panel.querySelector(".osm-route-message") : null;
		if (m) {
			m.textContent = this.message;
			m.className = "osm-route-message small" + (this.messagecss === "error" ? " error" : " opacitymedium");
		} else {
			this.render();
		}
	};

	Route.prototype.moveTo = function(from, to) {
		var s = this.state.stops;
		if (from === to || from < 0 || to < 0 || from >= s.length || to >= s.length) {
			return;
		}
		var moved = s.splice(from, 1)[0];
		s.splice(to, 0, moved);
		this.changed();
	};

	Route.prototype.button = function(label, title, onclick, css, icon) {
		var b = el("a", css || "button smallpaddingimp");
		b.href = "#";
		if (icon) {
			b.appendChild(el("span", "fa " + icon + " paddingright"));
		}
		b.appendChild(document.createTextNode(label));
		if (title) {
			b.title = title;
		}
		var self = this;
		b.addEventListener("click", function(e) {
			e.preventDefault();
			if (!self.busy) {
				onclick();
			}
		});
		return b;
	};

	Route.prototype.request = function(method, params, done) {
		var self = this, url = this.cfg.routeurl, init = {method: method, credentials: "same-origin", headers: {"Accept": "application/json"}};
		if (method === "GET") {
			/* Token also for reading (MAIN_SECURITY_CSRF_WITH_TOKEN=3) */
			var query = new URLSearchParams(params);
			query.set("token", this.cfg.token);
			url += "?" + query.toString();
		} else {
			var body = new FormData();
			Object.keys(params).forEach(function(k) { body.append(k, params[k]); });
			body.append("token", this.cfg.token);
			init.body = body;
		}
		return fetch(url, init)
			.then(function(r) {
				return r.text().then(function(text) {
					var data = null;
					try {
						data = JSON.parse(text);
					} catch (e) {
						data = null;
					}
					return data && typeof data === "object" ? data : {error: r.status === 403 || r.status === 401 ? "FORBIDDEN" : "SESSION"};
				});
			})
			.catch(function() {
				return {error: "NETWORK"};
			})
			.then(function(data) {
				if (data.error && self.txt["err_" + data.error] === undefined) {
					data.message = self.txt.unavailable;
				} else if (data.error) {
					data.message = self.txt["err_" + data.error];
				}
				done(data);
			});
	};

	/* ---------- Places of the route ---------- */

	/* Start of the route: {lat, lon, label}, {text} (address of the company, for a planner that takes addresses),
	 * {current: true} (Google Maps uses the position it knows) or null (start at the first stop), with a message.
	 * forplanner: name of the planner, or "" for the routing server. */
	Route.prototype.resolveStart = function(forplanner, done) {
		var cfg = this.cfg, txt = this.txt, start = this.state.start;
		if (start.type === "address") {
			done(isPoint(start) ? {lat: start.lat, lon: start.lon, label: start.label} : null, isPoint(start) ? "" : txt.nostart);
			return;
		}
		if (start.type === "device") {
			getPosition().then(function(pos) {
				if (pos) {
					pos.label = txt.startdevice;
					done(pos, "");
				} else if (forplanner === "google") {
					done({current: true}, "");
				} else {
					done(null, txt.nogps);
				}
			});
			return;
		}
		if (!cfg.company.address) {
			done(null, txt.nocompany);
			return;
		}
		if (forplanner === "google") {
			done({text: cfg.company.address}, "");	/* Google Maps shows an address better than coordinates */
			return;
		}
		if (isPoint(cfg.company)) {
			done({lat: cfg.company.lat, lon: cfg.company.lon, label: cfg.company.address}, "");
			return;
		}
		if (forplanner === "graphhopper") {
			done({text: cfg.company.address}, "");
			return;
		}
		/* Locate the company once (stored for the next times) */
		fetch(cfg.geocodeurl + "?mode=company", {credentials: "same-origin", headers: {"Accept": "application/json"}})
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data && typeof data.lat === "number" && typeof data.lon === "number") {
					cfg.company.lat = data.lat;
					cfg.company.lon = data.lon;
					done({lat: data.lat, lon: data.lon, label: cfg.company.address}, "");
				} else {
					done(null, txt.nocompany);
				}
			})
			.catch(function() {
				done(null, txt.nocompany);
			});
	};

	/* End of the route: point, or null when the route ends at the last stop */
	Route.prototype.endPoint = function(start) {
		var end = this.state.end;
		if (end.type === "start") {
			return (start && !start.current) ? start : null;
		}
		if (end.type === "address" && isPoint(end)) {
			return {lat: end.lat, lon: end.lon, label: end.label};
		}
		return null;
	};

	/* ---------- Routing server: line of the route and order of the stops ---------- */

	Route.prototype.places = function(start, end) {
		var list = this.state.stops.map(function(s) { return {lat: s.lat, lon: s.lon}; });
		if (start) {
			list.unshift(start);
		}
		if (end) {
			list.push(end);
		}
		return list;
	};

	Route.prototype.setBusy = function(busy, message) {
		this.busy = busy;
		if (this.panel) {
			this.panel.classList.toggle("osm-route-busy", busy);
		}
		if (message !== undefined) {
			this.say(message);
		}
	};

	Route.prototype.storeResult = function(data, start, end) {
		this.state.result = {
			distance: Number(data.distance) || 0,
			duration: Number(data.duration) || 0,
			legs: Array.isArray(data.legs) ? data.legs : [],
			geometry: typeof data.geometry === "string" ? data.geometry : "",
			approximate: data.approximate ? 1 : 0,
			start: start ? {lat: start.lat, lon: start.lon, label: start.label || ""} : null,
			end: end ? {lat: end.lat, lon: end.lon, label: end.label || ""} : null
		};
		this.save();
	};

	/* Compute the line, distance and time of the route; done(ok) is called at the end when given */
	Route.prototype.compute = function(done) {
		var self = this, txt = this.txt;
		done = done || function() {};
		if (!this.state.stops.length) {
			done(false);
			return;
		}
		this.setBusy(true, txt.working);
		this.resolveStart("", function(start, startmessage) {
			var end = self.endPoint(start);
			var places = self.places(start, end);
			if (places.length < 2) {
				self.setBusy(false);
				self.say(startmessage || txt.needplaces, "error");
				done(false);
				return;
			}
			self.request("POST", {action: "compute", points: places.map(coord).join(";")}, function(data) {
				self.setBusy(false);
				if (data.error) {
					self.say(data.message, "error");
					done(false);
					return;
				}
				self.storeResult(data, start, end);
				self.message = startmessage;
				self.messagecss = "";
				self.render();
				self.draw(true);
				done(true);
			});
		});
	};

	Route.prototype.optimize = function() {
		var self = this, txt = this.txt;
		if (this.state.stops.length < 2) {
			this.say(txt.needstops, "error");
			return;
		}
		this.setBusy(true, txt.working);
		this.resolveStart("", function(start, startmessage) {
			var endmode = "free", end = null;
			if (self.state.end.type === "start" && start) {
				endmode = "start";
			} else if (self.state.end.type === "address" && isPoint(self.state.end)) {
				endmode = "fixed";
				end = self.endPoint(start);
			}
			var places = self.places(start, end);
			self.request("POST", {action: "optimize", points: places.map(coord).join(";"), fixedstart: start ? 1 : 0, end: endmode}, function(data) {
				self.setBusy(false);
				if (data.error || !Array.isArray(data.order)) {
					self.say(data.message || txt.unavailable, "error");
					return;
				}
				var offset = start ? 1 : 0, stops = self.state.stops, ordered = [];
				data.order.forEach(function(index) {
					var i = parseInt(index, 10) - offset;
					if (i >= 0 && i < stops.length && ordered.indexOf(stops[i]) < 0) {
						ordered.push(stops[i]);
					}
				});
				if (ordered.length !== stops.length) {
					self.say(txt.unavailable, "error");
					return;
				}
				self.state.stops = ordered;
				self.parts = [];
				if (data.route && typeof data.route === "object" && !data.route.error) {
					data.route.approximate = data.approximate;
					self.storeResult(data.route, start, self.endPoint(start));
				} else {
					self.state.result = null;
					self.save();
				}
				self.message = [startmessage, data.approximate ? txt.approx : txt.optimized].filter(function(m) { return m; }).join(" ");
				self.messagecss = "";
				self.render();
				self.draw(true);
			});
		});
	};

	/* ---------- Planners (external sites) ---------- */

	/* Split the places in parts of at most max places, each part starting where the previous one ends.
	 * implicitfirst: the planner adds a start itself, which takes one place in the first part. */
	function splitParts(places, max, implicitfirst) {
		if (!max || places.length + (implicitfirst ? 1 : 0) <= max) {
			return [places];
		}
		var parts = [], i = 0;
		for (;;) {
			var size = (i === 0 && implicitfirst) ? max - 1 : max;
			parts.push(places.slice(i, i + size));
			if (i + size >= places.length) {
				break;
			}
			i += size - 1;	/* The next part starts at the last place of this one */
		}
		return parts;
	}

	/* URLs of the route in a planner: several parts when the planner takes fewer places (cfg.plannermax) */
	Route.prototype.urls = function(planner, start) {
		var cfg = this.cfg, stops = this.state.stops.map(function(s) { return {lat: s.lat, lon: s.lon}; });
		var places = stops.slice(0);
		var explicitstart = !!start && !start.current;
		if (explicitstart) {
			places.unshift(start);
		}
		var end = this.endPoint(start);
		if (end && !(end === start && !explicitstart)) {
			places.push(end);
		}
		function loc(p) {
			return p.text !== undefined ? p.text : coord(p);
		}
		var max = (cfg.plannermax && cfg.plannermax[planner]) ? Math.max(2, cfg.plannermax[planner]) : 0;
		if (planner === "google") {
			return splitParts(places, max, !explicitstart).map(function(part, n) {
				part = part.slice(0);
				var params = new URLSearchParams();
				params.set("api", "1");
				/* Without explicit start, Google uses the position of the device */
				var first = (n === 0 && !explicitstart) ? null : part.shift();
				if (first) {
					params.set("origin", loc(first));
				}
				var dest = part.pop() || first;
				params.set("destination", loc(dest));
				if (part.length) {
					params.set("waypoints", part.map(loc).join("|"));
				}
				params.set("travelmode", "driving");
				return "https://www.google.com/maps/dir/?" + params.toString();
			});
		}
		if (planner === "graphhopper") {
			return splitParts(places, max, !explicitstart).map(function(part, n) {
				var q = new URLSearchParams();
				if (n === 0 && !explicitstart) {
					q.append("point", "");	/* Empty start: GraphHopper lets the user type it */
				}
				part.forEach(function(p) { q.append("point", loc(p)); });
				q.append("profile", "car");
				return "https://graphhopper.com/maps/?" + q.toString();
			});
		}
		var q = new URLSearchParams();
		if (!explicitstart && places.length === 1) {
			q.append("loc", "");	/* Empty start: OSRM lets the user choose it */
		}
		places.forEach(function(p) { q.append("loc", coord(p)); });
		return ["https://map.project-osrm.org/?" + q.toString()];
	};

	Route.prototype.open = function(planner) {
		var self = this;
		if (!this.state.stops.length) {
			return;
		}
		var go = openLater();
		this.resolveStart(planner, function(start, message) {
			var urls = self.urls(planner, start);
			self.parts = urls.length > 1 ? urls : [];
			self.partsplanner = planner;
			self.message = message;
			self.messagecss = "";
			self.render();
			go(urls[0]);
		});
	};

	/* GPX file of the route: places as route points, and the line when computed */
	Route.prototype.gpx = function() {
		var state = this.state, result = state.result, name = state.label || this.txt.route;
		var out = '<?xml version="1.0" encoding="UTF-8"?>\n<gpx version="1.1" creator="Dolibarr OpenStreetMap" xmlns="http://www.topografix.com/GPX/1/1">\n';
		out += "<metadata><name>" + xml(name) + "</name></metadata>\n";
		state.stops.forEach(function(s) {
			out += '<wpt lat="' + s.lat.toFixed(6) + '" lon="' + s.lon.toFixed(6) + '"><name>' + xml(s.name) + "</name>" + (s.address ? "<desc>" + xml(s.address) + "</desc>" : "") + "</wpt>\n";
		});
		var places = state.stops.map(function(s) { return {lat: s.lat, lon: s.lon, label: s.name}; });
		if (result && result.start) {
			places.unshift(result.start);
		}
		if (result && result.end) {
			places.push(result.end);
		}
		out += "<rte><name>" + xml(name) + "</name>\n";
		places.forEach(function(p) {
			out += '<rtept lat="' + Number(p.lat).toFixed(6) + '" lon="' + Number(p.lon).toFixed(6) + '"><name>' + xml(p.label) + "</name></rtept>\n";
		});
		out += "</rte>\n";
		var line = result ? decodePolyline(result.geometry) : [];
		if (line.length) {
			out += "<trk><name>" + xml(name) + "</name><trkseg>\n";
			line.forEach(function(p) {
				out += '<trkpt lat="' + p[0].toFixed(5) + '" lon="' + p[1].toFixed(5) + '"/>\n';
			});
			out += "</trkseg></trk>\n";
		}
		out += "</gpx>\n";
		var blob = new Blob([out], {type: "application/gpx+xml"});
		var a = el("a");
		a.href = URL.createObjectURL(blob);
		a.download = (name.replace(/[^\w\-]+/g, "_").replace(/^_+|_+$/g, "") || "route") + ".gpx";
		document.body.appendChild(a);
		a.click();
		setTimeout(function() {
			URL.revokeObjectURL(a.href);
			a.remove();
		}, 1000);
	};

	/* ---------- Saved routes ---------- */

	Route.prototype.payload = function() {
		var state = this.state, result = state.result;
		var legs = result ? result.legs : [];
		var first = (result && result.start) ? 0 : -1;	/* Leg ending at the stop i: legs[i + first] */
		return JSON.stringify({
			label: state.label,
			shared: state.shared,
			start: {type: state.start.type, label: state.start.type === "address" ? state.start.label : (result && result.start ? result.start.label : ""), lat: result && result.start ? result.start.lat : state.start.lat, lon: result && result.start ? result.start.lon : state.start.lon},
			end: {type: state.end.type, label: state.end.label, lat: state.end.lat, lon: state.end.lon},
			stops: state.stops.map(function(s, i) {
				var leg = legs[i + first];
				return {type: s.type, id: s.id, name: s.name, address: s.address, lat: s.lat, lon: s.lon, leg_distance: leg ? leg.distance : null, leg_duration: leg ? leg.duration : null};
			}),
			distance: result ? result.distance : null,
			duration: result ? result.duration : null,
			geometry: result ? result.geometry : ""
		});
	};

	Route.prototype.store = function(asnew, computed) {
		var self = this, txt = this.txt;
		if (!this.state.label.trim()) {
			this.say(txt.needlabel, "error");
			var input = this.panel.querySelector(".osm-route-label");
			if (input) {
				input.focus();
			}
			return;
		}
		if (!computed && !this.state.result && this.cfg.routing) {
			/* Saved with its line and times when the routing service answers */
			this.compute(function() { self.store(asnew, true); });
			return;
		}
		var id = (asnew || !this.state.canwrite) ? 0 : this.state.routeid;
		this.setBusy(true);
		this.request("POST", {action: "save", id: id, data: this.payload()}, function(data) {
			self.setBusy(false);
			if (data.error || !data.id) {
				self.say(data.message || txt.unavailable, "error");
				return;
			}
			self.state.routeid = data.id;
			self.state.canwrite = 1;
			self.save();
			self.message = txt.saved;
			self.messagecss = "";
			self.render();
		});
	};

	Route.prototype.load = function(id) {
		var self = this;
		this.setBusy(true);
		this.request("GET", {action: "load", id: id}, function(data) {
			self.setBusy(false);
			if (data.error || !data.route) {
				self.say(data.message || self.txt.unavailable, "error");
				return;
			}
			self.state = stateFromSaved(data.route, self.cfg.start);
			self.parts = [];
			self.message = "";
			self.save();
			self.render();
			self.draw(true);
		});
	};

	/* ---------- Search of stops: third parties, contacts, members and addresses ---------- */

	Route.prototype.runSearch = function(q, final) {
		var self = this, seq = ++this.search.seq;
		this.search.q = q;
		this.search.info = this.txt.searching;
		this.renderResults();
		this.request("GET", {action: "search", q: q, final: final ? 1 : 0, target: this.search.target}, function(data) {
			if (seq !== self.search.seq) {
				return;	/* An older answer */
			}
			var items = [];
			(data.objects || []).forEach(function(o) {
				o.kind = "object";
				items.push(o);
			});
			(data.places || []).forEach(function(p) {
				p.kind = "place";
				items.push(p);
			});
			self.search.items = items;
			self.search.active = items.length ? 0 : -1;
			if (data.error) {
				self.search.info = data.message;
			} else if (!items.length) {
				self.search.info = (data.provider === "nominatim" && !final) ? self.txt.enterhint : self.txt.noresult;
			} else {
				self.search.info = (data.provider === "nominatim" && !final) ? self.txt.enterhint : "";
			}
			self.renderResults();
		});
	};

	Route.prototype.choose = function(item) {
		var self = this, txt = this.txt, target = this.search.target;
		this.search.items = [];
		this.search.info = "";
		this.search.seq++;
		var input = this.panel.querySelector(".osm-route-search");
		if (input) {
			input.value = "";
		}
		var label = item.kind === "object" ? item.name : item.label;
		function use(lat, lon) {
			if (target === "start" || target === "end") {
				self.state[target] = {type: "address", label: label, lat: lat, lon: lon};
				self.search.target = "stop";
				self.changed();
				return;
			}
			var key = item.kind === "object" ? item.key : "address-" + Number(lat).toFixed(5) + "," + Number(lon).toFixed(5);
			if (!self.add({key: key, type: item.kind === "object" ? item.type : "address", id: item.id || 0, name: label, address: item.address || "", lat: lat, lon: lon})) {
				self.renderResults();
			}
		}
		if (isPoint(item)) {
			use(item.lat, item.lon);
			return;
		}
		/* Object not located yet: locate it now (stored for the maps) */
		this.say(txt.locating);
		fetch(this.cfg.geocodeurl + "?" + new URLSearchParams({mode: item.type, id: item.id}).toString(), {credentials: "same-origin", headers: {"Accept": "application/json"}})
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data && typeof data.lat === "number" && typeof data.lon === "number") {
					self.message = "";
					use(data.lat, data.lon);
				} else {
					self.say(txt.notlocated.replace("__NAME__", label), "error");
				}
			})
			.catch(function() {
				self.say(txt.unavailable, "error");
			});
	};

	Route.prototype.renderResults = function() {
		var self = this, box = this.panel ? this.panel.querySelector(".osm-route-results") : null;
		if (!box) {
			return;
		}
		box.textContent = "";
		var items = this.search.items;
		if (!items.length && !this.search.info) {
			box.classList.add("hidden");
			return;
		}
		box.classList.remove("hidden");
		var lastkind = "";
		items.forEach(function(item, i) {
			if (item.kind !== lastkind) {
				box.appendChild(el("div", "osm-route-results-title opacitymedium small", item.kind === "object" ? self.txt.objects : self.txt.places));
				lastkind = item.kind;
			}
			var row = el("div", "osm-route-result" + (i === self.search.active ? " osm-route-result-active" : ""));
			row.setAttribute("role", "option");
			if (item.kind === "object") {
				var dot = el("span", "osm-route-dot " + ((item.natures && item.natures[0]) || "nonature") + "-back");
				row.appendChild(dot);
				row.appendChild(el("span", "osm-route-result-name", item.name));
				if (item.address) {
					row.appendChild(el("span", "opacitymedium small", " " + item.address));
				}
			} else {
				row.appendChild(el("span", "fa fa-map-marker-alt paddingright opacitymedium"));
				row.appendChild(el("span", "osm-route-result-name", item.label));
			}
			row.addEventListener("mousedown", function(e) {
				e.preventDefault();	/* Keep the focus in the field until the choice is made */
				self.choose(item);
			});
			box.appendChild(row);
		});
		if (this.search.info) {
			box.appendChild(el("div", "osm-route-results-info opacitymedium small", this.search.info));
		}
	};

	Route.prototype.renderSearch = function() {
		var self = this, txt = this.txt, wrap = el("div", "osm-route-searchbox");
		var placeholder = this.search.target === "start" ? txt.searchstart : (this.search.target === "end" ? txt.searchend : txt.searchph);
		var input = el("input", "flat osm-route-search");
		input.type = "search";
		input.autocomplete = "off";
		input.placeholder = placeholder;
		input.setAttribute("aria-label", placeholder);
		wrap.appendChild(input);
		if (this.search.target !== "stop") {
			wrap.appendChild(this.button(txt.cancel, "", function() {
				self.search.target = "stop";
				self.search.items = [];
				self.search.info = "";
				self.render();
			}, "osm-route-link osm-route-cancel"));
		}
		var results = el("div", "osm-route-results hidden");
		results.setAttribute("role", "listbox");
		wrap.appendChild(results);
		input.addEventListener("input", function() {
			clearTimeout(self.search.timer);
			var q = input.value.trim();
			if (q.length < 3) {
				self.search.seq++;
				self.search.items = [];
				self.search.info = "";
				self.renderResults();
				return;
			}
			self.search.timer = setTimeout(function() { self.runSearch(q, false); }, 350);
		});
		input.addEventListener("keydown", function(e) {
			var items = self.search.items;
			if (e.key === "ArrowDown" || e.key === "ArrowUp") {
				if (items.length) {
					e.preventDefault();
					self.search.active = (self.search.active + (e.key === "ArrowDown" ? 1 : items.length - 1)) % items.length;
					self.renderResults();
				}
			} else if (e.key === "Enter") {
				e.preventDefault();
				var q = input.value.trim();
				if (items.length && self.search.active >= 0 && self.search.q === q) {
					self.choose(items[self.search.active]);
				} else if (q.length >= 3) {
					clearTimeout(self.search.timer);
					self.runSearch(q, true);
				}
			} else if (e.key === "Escape") {
				self.search.items = [];
				self.search.info = "";
				self.renderResults();
			}
		});
		input.addEventListener("blur", function() {
			setTimeout(function() {
				self.search.items = [];
				self.search.info = "";
				self.renderResults();
			}, 200);
		});
		return wrap;
	};

	/* ---------- Panel: vertical box over the map, folded to a button when not used ---------- */

	var PANELKEY = "osm_route_panel";

	/* Panel over the map (Leaflet control at the top right) */
	Route.prototype.overlay = function() {
		var self = this, L = window.L;
		if (!this.map || !this.panel || !L || !L.Control) {
			return;
		}
		var Control = L.Control.extend({
			options: {position: "topright"},
			onAdd: function() {
				var box = L.DomUtil.create("div", "leaflet-control osm-route-control");
				box.appendChild(self.panel);
				L.DomEvent.disableClickPropagation(box);
				L.DomEvent.disableScrollPropagation(box);
				return box;
			}
		});
		this.panel.classList.add("osm-route-overlay");
		new Control().addTo(this.map);
		this.map.on("resize", function() { self.fitPanel(); });
		/* A popup opened under the open panel is moved beside it */
		this.map.on("popupopen", function(e) {
			setTimeout(function() {
				var el = e.popup && e.popup.getElement ? e.popup.getElement() : null;
				if (!el || self.panel.classList.contains("osm-route-folded")) {
					return;
				}
				var p = el.getBoundingClientRect(), b = self.panel.getBoundingClientRect();
				if (p.right > b.left - 10 && p.left < b.right && p.top < b.bottom && p.bottom > b.top) {
					self.map.panBy([Math.round(p.right - b.left + 20), 0]);
				}
			}, 300);
		});
	};

	/* The open panel is never higher than the map (it scrolls inside) */
	Route.prototype.fitPanel = function() {
		if (this.map && this.panel && this.panel.classList.contains("osm-route-overlay")) {
			this.panel.style.maxHeight = Math.max(160, this.map.getSize().y - 20) + "px";
		}
	};

	Route.prototype.setOpen = function(open) {
		this.open_ = !!open;
		try {
			window.localStorage.setItem(PANELKEY, this.open_ ? "1" : "0");
		} catch (e) {
			/* Ignore */
		}
		this.render();
	};

	Route.prototype.isOpen = function() {
		if (this.open_ === undefined) {
			var saved = null;
			try {
				saved = window.localStorage.getItem(PANELKEY);
			} catch (e) {
				saved = null;
			}
			/* Open on a computer, folded on a phone or a tablet (the map stays visible) */
			this.open_ = (saved === null) ? !this.cfg.mobile : saved === "1";
		}
		return this.open_;
	};

	/* A list is placed on the window under its button, so the box (which scrolls) never cuts it */
	function placeMenu(list) {
		var r = list.osmToggle.getBoundingClientRect();
		if (r.bottom < 0 || r.top > window.innerHeight || (r.width === 0 && r.height === 0)) {
			list.classList.add("hidden");
			return;
		}
		var width = list.offsetWidth, height = list.offsetHeight;
		var left = Math.max(4, Math.min(r.left, window.innerWidth - width - 8));
		var top = (r.bottom + 2 + height > window.innerHeight && r.top - height - 2 > 0) ? r.top - height - 2 : r.bottom + 2;
		list.style.left = left + "px";
		list.style.top = top + "px";
	}

	function placeMenus() {
		Array.prototype.forEach.call(document.querySelectorAll(".osm-route-menu-items:not(.hidden)"), placeMenu);
	}

	function closeMenus() {
		Array.prototype.forEach.call(document.querySelectorAll(".osm-route-menu-items"), function(m) { m.classList.add("hidden"); });
		Array.prototype.forEach.call(document.querySelectorAll(".osm-route-menu-toggle"), function(t) { t.setAttribute("aria-expanded", "false"); });
	}

	/* Button with a list of choices */
	Route.prototype.menu = function(label, icon, items, css) {
		var self = this, wrap = el("div", "osm-route-menu " + (css || ""));
		var toggle = el("a", "osm-btn osm-route-menu-toggle");
		toggle.href = "#";
		toggle.setAttribute("aria-haspopup", "true");
		toggle.setAttribute("aria-expanded", "false");
		if (icon) {
			toggle.appendChild(el("span", "fa " + icon + (label ? " paddingright" : "")));
		}
		if (label) {
			toggle.appendChild(document.createTextNode(label));
		}
		toggle.appendChild(el("span", "fa fa-caret-down osm-route-caret"));
		var list = el("div", "osm-route-menu-items hidden");
		list.setAttribute("role", "menu");
		items.forEach(function(item) {
			if (!item) {
				return;
			}
			var a = el("a", "osm-route-menu-item " + (item.css || ""));
			a.setAttribute("role", "menuitem");
			if (item.icon) {
				a.appendChild(el("span", "fa " + item.icon + " pictofixedwidth"));
			}
			a.appendChild(document.createTextNode(item.label));
			if (item.href) {
				a.href = item.href;
			} else {
				a.href = "#";
				a.addEventListener("click", function(e) {
					e.preventDefault();
					closeMenus();
					if (!self.busy) {
						item.onclick();
					}
				});
			}
			list.appendChild(a);
		});
		toggle.addEventListener("click", function(e) {
			e.preventDefault();
			var opening = list.classList.contains("hidden");
			closeMenus();
			if (!opening) {
				return;
			}
			list.classList.remove("hidden");
			toggle.setAttribute("aria-expanded", "true");
			placeMenu(list);
		});
		list.osmToggle = toggle;
		wrap.appendChild(toggle);
		wrap.appendChild(list);
		return wrap;
	};

	Route.prototype.select = function(options, value, onchange, label) {
		var lab = el("label", "osm-route-option");
		lab.appendChild(el("span", "osm-route-option-label", label));
		var sel = el("select", "flat");
		options.forEach(function(o) {
			var op = el("option", "", o[1]);
			op.value = o[0];
			op.selected = (value === o[0]);
			sel.appendChild(op);
		});
		sel.addEventListener("change", function() { onchange(sel.value); });
		lab.appendChild(sel);
		return lab;
	};

	Route.prototype.legOf = function(i) {
		var result = this.state.result;
		if (!result || !Array.isArray(result.legs)) {
			return null;
		}
		var index = result.start ? i : i - 1;
		return (index >= 0 && index < result.legs.length) ? result.legs[index] : null;
	};

	Route.prototype.render = function() {
		if (!this.panel) {
			return;
		}
		var self = this, txt = this.txt, state = this.state, stops = state.stops, result = state.result;
		var focused = document.activeElement && document.activeElement.classList.contains("osm-route-search");
		var open = this.isOpen() || this.search.target !== "stop" || this.picking;
		this.panel.textContent = "";
		this.panel.classList.toggle("osm-route-folded", !open);

		/* Title: name, number of stops, distance and time; a click folds or opens the panel */
		var title = el("a", "osm-route-title");
		title.href = "#";
		title.title = open ? txt.fold : txt.unfold;
		title.setAttribute("aria-expanded", open ? "true" : "false");
		title.appendChild(el("span", "fa fa-route paddingright"));
		title.appendChild(el("span", "osm-route-title-text", txt.route + (state.label ? ": " + state.label : "")));
		if (stops.length) {
			var summary = [open ? txt.stops.replace("__N__", stops.length) : String(stops.length)];
			if (result && open) {
				summary.push(fmtDistance(result.distance), fmtDuration(result.duration));
			}
			title.appendChild(el("span", "osm-route-summary opacitymedium", " - " + summary.join(" · ")));
		}
		title.appendChild(el("span", "fa " + (open ? "fa-chevron-up" : "fa-chevron-down") + " osm-route-fold"));
		title.addEventListener("click", function(e) {
			e.preventDefault();
			if (self.picking) {
				self.pick(false);
			}
			self.search.target = "stop";
			self.setOpen(!open);
		});
		this.panel.appendChild(title);
		if (!open) {
			this.refreshVisible();
			return;
		}
		var body = el("div", "osm-route-body");
		this.panel.appendChild(body);

		/* Start and finish */
		var opts = el("div", "osm-route-options");
		opts.appendChild(this.select([["company", txt.startcompany], ["device", txt.startdevice], ["address", state.start.type === "address" && state.start.label ? state.start.label : txt.startaddress]], state.start.type, function(v) {
			if (v === "address" && !isPoint(state.start)) {
				self.search.target = "start";
				self.render();
				return;
			}
			state.start = {type: v, label: v === "address" ? state.start.label : "", lat: v === "address" ? state.start.lat : null, lon: v === "address" ? state.start.lon : null};
			self.changed();
		}, txt.start));
		if (state.start.type === "address") {
			opts.appendChild(this.button(txt.change, "", function() { self.search.target = "start"; self.render(); }, "osm-route-link osm-route-change"));
		}
		opts.appendChild(this.select([["last", txt.endlast], ["start", txt.endstart], ["address", state.end.type === "address" && state.end.label ? state.end.label : txt.endaddress]], state.end.type, function(v) {
			if (v === "address" && !isPoint(state.end)) {
				self.search.target = "end";
				self.render();
				return;
			}
			state.end = {type: v, label: v === "address" ? state.end.label : "", lat: v === "address" ? state.end.lat : null, lon: v === "address" ? state.end.lon : null};
			self.changed();
		}, txt.end));
		if (state.end.type === "address") {
			opts.appendChild(this.button(txt.change, "", function() { self.search.target = "end"; self.render(); }, "osm-route-link osm-route-change"));
		}
		body.appendChild(opts);

		/* Search to add a stop (or to choose the start or the finish), pick on the map, add the markers shown */
		body.appendChild(this.renderSearch());
		if (this.search.target === "stop" && (this.setPicking || this.visible)) {
			var tools = el("div", "osm-route-addtools");
			if (this.setPicking) {
				tools.appendChild(this.button(this.picking ? txt.pickstop : txt.pick, txt.pickhint, function() { self.pick(!self.picking); }, "osm-btn osm-route-pickbtn" + (this.picking ? " osm-route-picking" : ""), "fa-hand-pointer"));
			}
			if (this.visible) {
				tools.appendChild(this.button(txt.addvisible, txt.addvisibletitle, function() { self.addVisible(); }, "osm-btn osm-route-addvisible", "fa-map-marked-alt"));
			}
			body.appendChild(tools);
		}
		if (this.picking) {
			body.appendChild(el("div", "osm-route-pickhint", txt.pickhint));
		}

		if (!stops.length) {
			body.appendChild(el("div", "osm-route-hint opacitymedium", txt.hint));
			if (this.last) {
				var cont = el("div", "osm-route-continue");
				cont.appendChild(this.button(txt.continuelast.replace("__NAME__", this.last.label || txt.stops.replace("__N__", this.last.stops.length)), "", function() {
					self.state = self.last;
					self.last = null;
					self.parts = [];
					self.message = "";
					self.render();
					self.draw(true);
				}, "osm-route-link", "fa-history"));
				body.appendChild(cont);
			}
			body.appendChild(this.renderLoad());
		} else {
			body.appendChild(this.renderStops());
			body.appendChild(this.renderActions());
			body.appendChild(this.renderSave());
		}
		body.appendChild(el("div", "osm-route-message small" + (this.messagecss === "error" ? " error" : " opacitymedium"), this.message));
		if (this.parts.length > 1) {
			var parts = el("div", "osm-route-parts small");
			var planner = this.partsplanner || "google";
			parts.appendChild(el("div", "opacitymedium", txt.parts.replace("__P__", this.cfg.planners[planner] || planner).replace("__N__", (this.cfg.plannermax && this.cfg.plannermax[planner]) || "")));
			this.parts.forEach(function(url, i) {
				var a = el("a", "osm-btn", txt.openpart.replace("__N__", i + 1));
				a.href = url;
				a.target = "_blank";
				a.rel = "noopener noreferrer";
				parts.appendChild(a);
			});
			body.appendChild(parts);
		}
		this.refreshVisible();
		this.fitPanel();
		if (focused || this.search.target !== "stop") {
			var input = this.panel.querySelector(".osm-route-search");
			if (input) {
				input.focus();
			}
		}
	};

	Route.prototype.renderStops = function() {
		var self = this, txt = this.txt, stops = this.state.stops, result = this.state.result;
		var wrap = el("div", "osm-route-stopsbox");
		var ol = el("ol", "osm-route-stops");
		var dragfrom = -1;
		stops.forEach(function(s, i) {
			var li = el("li", "osm-route-stop");
			li.draggable = true;
			li.title = txt.drag;
			var line = el("div", "osm-route-stopline");
			line.appendChild(el("span", "osm-route-handle fa fa-grip-vertical opacitymedium"));
			var name = el("span", "osm-route-name");
			if (s.type !== "address" && self.cfg.cardurls[s.type] && s.id) {
				var a = el("a", "", s.name);
				a.href = self.cfg.cardurls[s.type] + s.id;
				name.appendChild(a);
			} else {
				name.textContent = s.name;
			}
			line.appendChild(name);
			var tools = el("span", "osm-route-tools");
			if (self.cfg.mobile) {
				var nav = el("a", "osm-route-btn");
				nav.href = navigationUrl(s, s.name);
				nav.title = txt.navigate;
				nav.appendChild(el("span", "fa fa-location-arrow"));
				tools.appendChild(nav);
			}
			tools.appendChild(self.button("↑", txt.up, function() { self.moveTo(i, i - 1); }, "osm-route-btn"));
			tools.appendChild(self.button("↓", txt.down, function() { self.moveTo(i, i + 1); }, "osm-route-btn"));
			tools.appendChild(self.button("✕", txt.remove, function() { stops.splice(i, 1); self.changed(); }, "osm-route-btn"));
			line.appendChild(tools);
			li.appendChild(line);
			var leg = self.legOf(i);
			if (s.address || leg) {
				var info = el("div", "osm-route-address opacitymedium small");
				if (leg) {
					info.appendChild(el("span", "osm-route-leg", fmtDistance(leg.distance) + " · " + fmtDuration(leg.duration)));
				}
				if (s.address) {
					info.appendChild(document.createTextNode((leg ? " - " : "") + s.address));
				}
				li.appendChild(info);
			}
			li.addEventListener("dragstart", function(e) {
				dragfrom = i;
				li.classList.add("osm-route-dragging");
				if (e.dataTransfer) {
					e.dataTransfer.effectAllowed = "move";
					e.dataTransfer.setData("text/plain", String(i));
				}
			});
			li.addEventListener("dragend", function() {
				li.classList.remove("osm-route-dragging");
			});
			li.addEventListener("dragover", function(e) {
				e.preventDefault();
				li.classList.add("osm-route-dragover");
			});
			li.addEventListener("dragleave", function() {
				li.classList.remove("osm-route-dragover");
			});
			li.addEventListener("drop", function(e) {
				e.preventDefault();
				li.classList.remove("osm-route-dragover");
				if (dragfrom >= 0) {
					self.moveTo(dragfrom, i);
				}
			});
			ol.appendChild(li);
		});
		wrap.appendChild(ol);
		if (result && result.end) {
			var last = result.legs && result.legs.length ? result.legs[result.legs.length - 1] : null;
			wrap.appendChild(el("div", "osm-route-finish opacitymedium small", txt.finish + ": " + (this.state.end.type === "start" ? txt.endstart : (result.end.label || txt.endaddress)) + (last ? " - " + fmtDistance(last.distance) + " · " + fmtDuration(last.duration) : "")));
		}
		return wrap;
	};

	/* Actions: show and order with the routing server, open in a planner (list), other actions (list) */
	Route.prototype.renderActions = function() {
		var self = this, txt = this.txt, cfg = this.cfg, state = this.state;
		var actions = el("div", "osm-route-actions");
		if (cfg.routing) {
			actions.appendChild(this.button(txt.show, "", function() { self.compute(); }, "osm-btn osm-btn-primary osm-route-show", "fa-draw-polygon"));
			actions.appendChild(this.button(txt.optimize, txt.optimizetitle, function() { self.optimize(); }, "osm-btn osm-route-optimize", "fa-random"));
		}
		if (cfg.service) {
			/* The planner of the setup first */
			var planners = [cfg.service].concat(Object.keys(cfg.planners).filter(function(p) { return p !== cfg.service; }));
			actions.appendChild(this.menu(txt.openinmenu, "fa-external-link-alt", planners.map(function(p) {
				return {label: cfg.planners[p] || p, icon: "fa-directions", css: "osm-route-planner osm-route-planner-" + p, onclick: function() { self.open(p); }};
			}), "osm-route-openin"));
		}
		actions.appendChild(this.menu("", "fa-ellipsis-h", [
			{label: txt.gpx, icon: "fa-download", css: "osm-route-gpx", onclick: function() { self.gpx(); }},
			state.routeid ? {label: txt.card, icon: "fa-print", css: "osm-route-card", href: cfg.routesurl + "?id=" + state.routeid} : null,
			state.routeid ? {label: txt.saveas, icon: "fa-copy", css: "osm-route-saveas", onclick: function() { self.store(true); }} : null,
			{label: txt.clear, icon: "fa-eraser", css: "osm-route-clear", onclick: function() { self.clear(); }},
			(state.routeid && state.canwrite) ? {label: txt.deleteroute, icon: "fa-trash-alt", css: "osm-route-delete", onclick: function() { self.remove(); }} : null
		], "osm-route-more"));
		return actions;
	};

	Route.prototype.renderSave = function() {
		var self = this, txt = this.txt, state = this.state;
		var box = el("div", "osm-route-save");
		var input = el("input", "flat osm-route-label");
		input.type = "text";
		input.maxLength = 255;
		input.placeholder = txt.label;
		input.setAttribute("aria-label", txt.label);
		input.value = state.label;
		input.addEventListener("input", function() {
			state.label = input.value;
			self.save();
		});
		var row = el("div", "osm-route-saverow");
		row.appendChild(input);
		row.appendChild(this.button(state.routeid && state.canwrite ? txt.update : txt.save, "", function() { self.store(false); }, "osm-btn osm-route-savebtn", "fa-save"));
		box.appendChild(row);
		var lab = el("label", "osm-route-shared small");
		var cb = el("input");
		cb.type = "checkbox";
		cb.checked = !!state.shared;
		cb.addEventListener("change", function() {
			state.shared = cb.checked ? 1 : 0;
			self.save();
		});
		lab.appendChild(cb);
		lab.appendChild(document.createTextNode(" " + txt.shared));
		box.appendChild(lab);
		box.appendChild(this.renderLoad());
		return box;
	};

	/* List of the saved routes (loaded when opened) and link to all routes */
	Route.prototype.renderLoad = function() {
		var self = this, txt = this.txt, cfg = this.cfg;
		var load = el("div", "osm-route-load");
		var sel = el("select", "flat");
		var first = el("option", "", txt.savedroutes);
		first.value = "";
		sel.appendChild(first);
		var loaded = false;
		sel.addEventListener("focus", function() {
			if (loaded) {
				return;
			}
			loaded = true;
			self.request("GET", {action: "list"}, function(data) {
				(data.routes || []).forEach(function(r) {
					var op = el("option", "", r.label + " (" + txt.stops.replace("__N__", r.nbstops) + (r.mine ? "" : " - " + r.author) + ")");
					op.value = r.id;
					sel.appendChild(op);
				});
			});
		});
		sel.addEventListener("change", function() {
			if (sel.value) {
				self.load(sel.value);
			}
		});
		load.appendChild(sel);
		var all = el("a", "osm-route-link osm-route-all", txt.allroutes);
		all.href = cfg.routesurl;
		load.appendChild(all);
		return load;
	};

	/* Stops of the markers shown (legend and visible part of the map) that are not in the route yet */
	Route.prototype.visibleNew = function() {
		var self = this, list = [];
		(this.visible ? this.visible() : []).forEach(function(stop) {
			stop = cleanStop(stop);
			if (stop && !self.state.stops.some(function(s) { return s.key === stop.key; }) && !list.some(function(s) { return s.key === stop.key; })) {
				list.push(stop);
			}
		});
		return list;
	};

	/* Label of the button "Add the markers shown": number of markers, greyed when none or too many */
	Route.prototype.refreshVisible = function() {
		var btn = this.panel ? this.panel.querySelector(".osm-route-addvisible") : null;
		if (!btn || !this.visible) {
			return;
		}
		var n = this.visibleNew().length, max = this.cfg.addvisiblemax;
		var label = btn.lastChild;
		label.textContent = (n === 1 ? this.txt.addvisible1 : this.txt.addvisible.replace("__N__", n));
		var off = (n === 0 || n > max);
		btn.classList.toggle("osm-route-disabled", off);
		btn.title = n > max ? this.txt.addvisibletoomany.replace("__N__", n).replace("__MAX__", max) : this.txt.addvisibletitle;
	};

	/* Add the markers shown, only when they are a few (cfg.addvisiblemax) */
	Route.prototype.addVisible = function() {
		var self = this, stops = this.visibleNew(), max = this.cfg.addvisiblemax;
		if (!stops.length) {
			this.say(this.txt.addvisiblenone, "error");
			return;
		}
		if (stops.length > max) {
			this.say(this.txt.addvisibletoomany.replace("__N__", stops.length).replace("__MAX__", max), "error");
			return;
		}
		if (this.state.stops.length + stops.length + 2 > this.cfg.maxplaces) {
			this.say(this.txt.toomany, "error");
			return;
		}
		stops.forEach(function(stop) { self.state.stops.push(stop); });
		this.changed();
		this.say(this.txt.addedn.replace("__N__", stops.length));
	};

	/* Picking on the map: a click on a marker adds or removes it; a click on the number of a stop removes it */
	Route.prototype.pick = function(on) {
		this.picking = !!on;
		if (this.setPicking) {
			this.setPicking(this.picking);
		}
		if (this.map && this.map.getContainer) {
			this.map.getContainer().classList.toggle("osm-route-picking-map", this.picking);
		}
		this.message = "";
		this.render();
	};

	Route.prototype.togglePick = function(stop) {
		stop = cleanStop(stop);
		if (!stop) {
			return;
		}
		var index = -1;
		this.state.stops.forEach(function(s, i) {
			if (s.key === stop.key) {
				index = i;
			}
		});
		if (index >= 0) {
			this.state.stops.splice(index, 1);
			this.changed();
			this.say(this.txt.pickremoved.replace("__NAME__", stop.name));
		} else if (this.add(stop)) {
			this.say(this.txt.pickadded.replace("__NAME__", stop.name).replace("__N__", this.state.stops.length));
		}
	};

	/* ---------- Drawing on the map ---------- */

	Route.prototype.draw = function(fit) {
		if (!this.layer) {
			return;
		}
		var L = window.L, layer = this.layer, result = this.state.result, bounds = [];
		layer.clearLayers();
		function num(text, css) {
			return L.divIcon({className: "osm-route-num-icon", html: '<div class="osm-route-num ' + css + '">' + text + "</div>", iconSize: [22, 22], iconAnchor: [11, 11]});
		}
		if (result && result.geometry) {
			var line = decodePolyline(result.geometry);
			if (line.length) {
				L.polyline(line, {color: "#2563eb", weight: 5, opacity: 0.75}).addTo(layer);
				line.forEach(function(p) { bounds.push(p); });
			}
		}
		if (result && result.start) {
			var sm = L.marker([result.start.lat, result.start.lon], {icon: num("S", "osm-route-num-start"), zIndexOffset: 1000});
			sm.bindTooltip(result.start.label || this.txt.start);
			sm.addTo(layer);
			bounds.push([result.start.lat, result.start.lon]);
		}
		if (result && result.end && this.state.end.type === "address") {
			var em = L.marker([result.end.lat, result.end.lon], {icon: num("F", "osm-route-num-end"), zIndexOffset: 1000});
			em.bindTooltip(result.end.label || this.txt.finish);
			em.addTo(layer);
			bounds.push([result.end.lat, result.end.lon]);
		}
		var self = this;
		this.state.stops.forEach(function(s, i) {
			var m = L.marker([s.lat, s.lon], {icon: num(String(i + 1), ""), zIndexOffset: 1000});
			m.bindTooltip(s.name);
			m.on("click", function() {
				if (self.picking) {
					self.togglePick(s);
				}
			});
			m.addTo(layer);
			bounds.push([s.lat, s.lon]);
		});
		if (fit && bounds.length) {
			this.map.fitBounds(bounds, {padding: [30, 30], maxZoom: 15});
		}
	};

	window.OsmDirections.Route = Route;
	window.OsmDirections.navigationUrl = navigationUrl;
	window.OsmDirections.decodePolyline = decodePolyline;
	window.OsmDirections.fmtDistance = fmtDistance;
	window.OsmDirections.fmtDuration = fmtDuration;
})(window);
