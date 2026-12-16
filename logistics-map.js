// Map of the "Rapport" tab of the Logistique page: one marker per date whose roadmap gives
// coordinates, read from data-report-map (Leaflet and OpenStreetMap tiles). Validated outings are
// filled discs, proposals hollow ones.
document.addEventListener("DOMContentLoaded", () => {
  const element = document.querySelector("[data-report-map]");
  if (!element || typeof L === "undefined") {
    return;
  }
  const points = JSON.parse(element.dataset.reportMap);
  const color = getComputedStyle(document.documentElement).getPropertyValue("--sea").trim() || "#1f6f78";
  const map = L.map(element, { scrollWheelZoom: false });
  // The tile servers of OpenStreetMap refuse requests without a Referer, which the site's
  // "Referrer-Policy: same-origin" would leave out: the tiles send the origin of the site.
  L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
    maxZoom: 18,
    referrerPolicy: "strict-origin-when-cross-origin",
    attribution: element.dataset.attribution,
  }).addTo(map);
  const text = (value) => {
    const span = document.createElement("span");
    span.textContent = value;
    return span.innerHTML;
  };
  const markers = points.map((point) => L.circleMarker([point.lat, point.lng], {
    radius: 8,
    color,
    weight: 2,
    fillColor: point.proposal ? "#ffffff" : color,
    fillOpacity: point.proposal ? 0.9 : 0.75,
    dashArray: point.proposal ? "3 3" : null,
  })
    .bindPopup(`<strong><a href="${text(point.url)}">${text(point.title)}</a></strong><br>${text(point.date)}${point.location ? ` · ${text(point.location)}` : ""}<br><em>${text(point.status)}</em>`)
    .addTo(map));
  // Without any placed date, the map shows France.
  if (markers.length === 0) {
    map.setView([46.6, 2.4], 5);
  } else {
    map.fitBounds(L.featureGroup(markers).getBounds().pad(0.2), { maxZoom: 12 });
  }
});
