// "Rapport" tab of the Logistique page and "Carte" view of the advanced views: masonry of the
// blocks of the report, and the map: one marker per date placed by its position, read from
// data-report-map (Leaflet and OpenStreetMap tiles), labelled with its place. Validated outings
// are filled discs, the other dates hollow ones.
document.addEventListener("DOMContentLoaded", () => {
  // Masonry of the blocks of the report: each block spans as many rows of the grid (4px) as its
  // height, recomputed whenever a block changes size (map loaded, window resized, fonts).
  const masonry = document.querySelector("[data-report-masonry]");
  if (masonry && "ResizeObserver" in window) {
    masonry.classList.add("is-masonry");
    const blocks = [...masonry.children];
    const layout = () => blocks.forEach((block) => {
      const height = block.getBoundingClientRect().height + parseFloat(getComputedStyle(block).marginBottom);
      block.style.gridRowEnd = `span ${Math.ceil(height / 4)}`;
    });
    const observer = new ResizeObserver(layout);
    blocks.forEach((block) => observer.observe(block));
  }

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
    // Label: the "Lieu" of the date (its title when it has none).
    .bindTooltip(point.location || point.title, { permanent: true, direction: "right", offset: [10, 0], className: "report-map-label" })
    .bindPopup(`<strong>${point.url ? `<a href="${text(point.url)}">${text(point.title)}</a>` : text(point.title)}</strong><br>${text(point.date)}${point.location ? ` · ${text(point.location)}` : ""}<br><em>${text(point.status)}</em>`)
    .addTo(map));
  // Without any placed date, the map shows France.
  if (markers.length === 0) {
    map.setView([46.6, 2.4], 5);
  } else {
    map.fitBounds(L.featureGroup(markers).getBounds().pad(0.2), { maxZoom: 12 });
  }
});
