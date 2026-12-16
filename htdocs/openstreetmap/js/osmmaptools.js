/* Module OpenStreetMap: tools of the maps (my location, full screen, print, search of markers) */
(function(window) {
	"use strict";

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

	/* Small button of a Leaflet control */
	function toolButton(bar, icon, title, onclick) {
		var a = el("a", "osm-tool");
		a.href = "#";
		a.title = title;
		a.setAttribute("role", "button");
		a.setAttribute("aria-label", title);
		a.appendChild(el("span", "fa " + icon));
		a.addEventListener("click", function(e) {
			e.preventDefault();
			onclick(a);
		});
		bar.appendChild(a);
		return a;
	}

	/* options: txt (texts), locate, fullscreen, print (true to add the button),
	 * search: {markers: function returning the markers, group: cluster group} */
	function MapTools(map, options) {
		var L = window.L, txt = options.txt || {}, self = this;
		this.map = map;
		this.txt = txt;
		var Bar = L.Control.extend({
			options: {position: "topleft"},
			onAdd: function() {
				var bar = L.DomUtil.create("div", "leaflet-bar leaflet-control osm-tools");
				L.DomEvent.disableClickPropagation(bar);
				L.DomEvent.disableScrollPropagation(bar);
				if (options.locate) {
					self.locateButton = toolButton(bar, "fa-crosshairs", txt.locate, function() { self.locate(); });
				}
				if (options.fullscreen) {
					self.fullButton = toolButton(bar, "fa-expand", txt.fullscreen, function() { self.toggleFullscreen(); });
				}
				if (options.print) {
					toolButton(bar, "fa-print", txt.print, function() { self.print(); });
				}
				if (options.search) {
					self.searchButton = toolButton(bar, "fa-search", txt.search, function() { self.toggleSearch(); });
				}
				return bar;
			}
		});
		new Bar().addTo(map);
		if (options.search) {
			this.markers = options.search.markers;
			this.group = options.search.group || null;
			this.buildSearch();
		}
		if (options.fullscreen) {
			document.addEventListener("fullscreenchange", function() { self.fullscreenChanged(); });
			document.addEventListener("keydown", function(e) {
				if (e.key === "Escape" && self.pseudo) {
					self.toggleFullscreen();
				}
			});
		}
	}

	/* My location: centre the map on the position of the device (https needed) */
	MapTools.prototype.locate = function() {
		var self = this, map = this.map, L = window.L;
		if (!window.isSecureContext || !navigator.geolocation) {
			window.alert(this.txt.locatehttps);
			return;
		}
		if (this.locateButton) {
			this.locateButton.classList.add("osm-tool-busy");
		}
		map.once("locationfound", function(e) {
			if (self.locateButton) {
				self.locateButton.classList.remove("osm-tool-busy");
			}
			if (self.me) {
				map.removeLayer(self.me);
			}
			self.me = L.layerGroup([
				L.circle(e.latlng, {radius: e.accuracy, weight: 1, color: "#2563eb", fillOpacity: 0.08, interactive: false}),
				L.circleMarker(e.latlng, {radius: 8, weight: 3, color: "#fff", fillColor: "#2563eb", fillOpacity: 1}).bindTooltip(self.txt.here)
			]).addTo(map);
		});
		map.once("locationerror", function() {
			if (self.locateButton) {
				self.locateButton.classList.remove("osm-tool-busy");
			}
			window.alert(self.txt.locateerror);
		});
		map.locate({setView: true, maxZoom: 15, enableHighAccuracy: true, timeout: 15000});
	};

	/* Full screen of the map; without the full screen API (iPhone), the map covers the window */
	MapTools.prototype.toggleFullscreen = function() {
		var box = this.map.getContainer();
		if (document.fullscreenElement === box) {
			document.exitFullscreen();
			return;
		}
		if (this.pseudo) {
			this.pseudo = false;
			box.classList.remove("osm-map-fullwindow");
			document.documentElement.classList.remove("osm-map-fullwindow-on");
			this.fullscreenChanged();
			return;
		}
		if (box.requestFullscreen && document.fullscreenEnabled) {
			box.requestFullscreen().catch(function() {});
			return;
		}
		this.pseudo = true;
		box.classList.add("osm-map-fullwindow");
		document.documentElement.classList.add("osm-map-fullwindow-on");
		this.fullscreenChanged();
	};

	MapTools.prototype.fullscreenChanged = function() {
		var on = (document.fullscreenElement === this.map.getContainer()) || this.pseudo;
		if (this.fullButton) {
			this.fullButton.firstChild.className = "fa " + (on ? "fa-compress" : "fa-expand");
			this.fullButton.title = on ? this.txt.fullscreenexit : this.txt.fullscreen;
		}
		var map = this.map;
		setTimeout(function() { map.invalidateSize(); }, 200);
	};

	/* Print the map, or save it as PDF with the dialog of the browser */
	MapTools.prototype.print = function() {
		var map = this.map, root = document.documentElement;
		root.classList.add("osm-printing");
		map.getContainer().classList.add("osm-print-map");
		map.invalidateSize();
		var done = function() {
			root.classList.remove("osm-printing");
			map.getContainer().classList.remove("osm-print-map");
			map.invalidateSize();
			window.removeEventListener("afterprint", done);
		};
		window.addEventListener("afterprint", done);
		setTimeout(function() { window.print(); }, 600);	/* Time to load the tiles of the new size */
	};

	/* Search of markers by name or address: a choice zooms to the marker and opens its popup */
	MapTools.prototype.buildSearch = function() {
		var self = this, L = window.L;
		var Box = L.Control.extend({
			options: {position: "topleft"},
			onAdd: function() {
				var box = L.DomUtil.create("div", "leaflet-control osm-search hidden");
				L.DomEvent.disableClickPropagation(box);
				L.DomEvent.disableScrollPropagation(box);
				var input = el("input", "flat osm-search-input");
				input.type = "search";
				input.placeholder = self.txt.searchph;
				input.setAttribute("aria-label", self.txt.searchph);
				var list = el("div", "osm-search-results");
				box.appendChild(input);
				box.appendChild(list);
				input.addEventListener("input", function() { self.searchRender(input.value); });
				input.addEventListener("keydown", function(e) {
					if (e.key === "Enter") {
						e.preventDefault();
						var first = list.querySelector("a");
						if (first) {
							first.click();
						}
					} else if (e.key === "Escape") {
						self.toggleSearch(false);
					}
				});
				self.searchBox = box;
				self.searchInput = input;
				self.searchList = list;
				return box;
			}
		});
		new Box().addTo(this.map);
	};

	MapTools.prototype.toggleSearch = function(open) {
		if (!this.searchBox) {
			return;
		}
		open = (open === undefined) ? this.searchBox.classList.contains("hidden") : open;
		this.searchBox.classList.toggle("hidden", !open);
		if (open) {
			this.searchInput.focus();
			this.searchRender(this.searchInput.value);
		}
	};

	/* Case and accents ignored */
	function fold(text) {
		var t = String(text || "").toLowerCase();
		return t.normalize ? t.normalize("NFD").replace(/[\u0300-\u036f]/g, "") : t;
	}

	MapTools.prototype.searchRender = function(q) {
		var self = this, list = this.searchList, words = fold(q).split(/\s+/).filter(function(w) { return w; });
		list.textContent = "";
		if (!words.length) {
			return;
		}
		var found = [];
		(this.markers() || []).forEach(function(m) {
			var name = m.osmName || "";
			var text = fold(name + " " + (m.osmText || ""));
			if (words.every(function(w) { return text.indexOf(w) >= 0; })) {
				found.push({marker: m, name: name, more: m.osmText || ""});
			}
		});
		if (!found.length) {
			list.appendChild(el("div", "osm-search-none opacitymedium small", this.txt.searchnone));
			return;
		}
		found.slice(0, 12).forEach(function(f) {
			var a = el("a", "osm-search-result");
			a.href = "#";
			a.appendChild(el("span", "osm-search-name", f.name));
			if (f.more) {
				a.appendChild(el("span", "opacitymedium small", " " + f.more));
			}
			a.addEventListener("click", function(e) {
				e.preventDefault();
				self.show(f.marker);
			});
			list.appendChild(a);
		});
		if (found.length > 12) {
			list.appendChild(el("div", "osm-search-none opacitymedium small", this.txt.searchmore.replace("__N__", found.length - 12)));
		}
	};

	/* Show a marker out of its cluster, then its popup (or its tooltip when it has none) */
	MapTools.prototype.show = function(marker) {
		var map = this.map;
		function open() {
			if (marker.getPopup && marker.getPopup()) {
				marker.openPopup();
			} else if (marker.getTooltip && marker.getTooltip()) {
				marker.openTooltip();
			}
		}
		if (this.group && this.group.hasLayer(marker) && this.group.zoomToShowLayer) {
			this.group.zoomToShowLayer(marker, open);
		} else if (map.hasLayer(marker)) {
			map.setView(marker.getLatLng(), Math.max(map.getZoom(), 16));
			open();
		}
	};

	window.OsmMapTools = MapTools;
})(window);
