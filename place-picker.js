// Position of the place of a date (date form, folded block under the "Lieu" field): a small map,
// drawn when the block is first opened, where the point is placed by searching the "Lieu à
// géolocaliser" field (the "Lieu" shown when it is empty) with Nominatim (OpenStreetMap), by a
// click or by moving it. The coordinates ("lat,lng") go to a hidden field of the date; the point
// is labelled with the "Lieu" shown.
document.addEventListener("DOMContentLoaded", () => {
  const picker = document.querySelector("[data-place-picker]");
  if (!picker || typeof L === "undefined") {
    return;
  }
  const value = picker.querySelector("[data-place-value]");
  const status = picker.querySelector("[data-place-status]");
  const state = picker.querySelector("[data-place-state]");
  const place = document.getElementById(picker.dataset.placeField);
  const placeName = () => (place ? place.value.trim() : "");
  const query = picker.querySelector("[data-place-query]");
  const queryText = () => query.value.trim() || placeName();
  const searchButton = picker.querySelector("[data-place-search]");
  const text = picker.dataset;
  // OpenStreetMap refuses requests without a Referer, which the site's policy would leave out.
  const referrerPolicy = "strict-origin-when-cross-origin";

  let map = null;
  let marker = null;
  const label = () => {
    if (marker) {
      marker.unbindTooltip();
      if (placeName() !== "") {
        marker.bindTooltip(placeName(), { permanent: true, direction: "right", offset: [12, -20] });
      }
    }
  };
  const show = (placed) => {
    status.textContent = placed ? text.textSet : text.textNone;
    state.textContent = placed ? text.textPlacedShort : text.textUnplacedShort;
    state.classList.toggle("is-placed", placed);
  };
  const save = (latlng) => {
    value.value = `${latlng.lat.toFixed(6)},${latlng.lng.toFixed(6)}`;
    show(true);
  };
  const placeAt = (latlng, zoom) => {
    if (marker) {
      marker.setLatLng(latlng);
    } else {
      marker = L.marker(latlng, { draggable: true, autoPan: true }).addTo(map);
      marker.on("dragend", () => save(marker.getLatLng()));
    }
    label();
    save(marker.getLatLng());
    if (zoom) {
      map.setView(latlng, zoom);
    }
  };

  const draw = () => {
    map = L.map(picker.querySelector("[data-place-map]"), { scrollWheelZoom: false });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 18,
      referrerPolicy,
      attribution: text.attribution,
    }).addTo(map);
    const [lat, lng] = value.value.split(",").map(Number);
    if (value.value !== "" && Number.isFinite(lat) && Number.isFinite(lng)) {
      placeAt(L.latLng(lat, lng), 14);
    } else {
      map.setView([46.6, 2.4], 5);
      show(false);
    }
    map.on("click", (event) => placeAt(event.latlng));
  };
  picker.addEventListener("toggle", () => {
    if (picker.open && map === null) {
      draw();
    } else if (picker.open) {
      map.invalidateSize();
    }
  });
  // Already open when the page loads (state kept by the browser): drawn at once.
  if (picker.open) {
    draw();
  }
  place?.addEventListener("input", label);

  // Enter in the field searches the place instead of sending the form.
  query.addEventListener("keydown", (event) => {
    if (event.key === "Enter") {
      event.preventDefault();
      searchButton.click();
    }
  });
  searchButton.addEventListener("click", async () => {
    if (queryText() === "") {
      status.textContent = text.textNoPlace;
      return;
    }
    status.textContent = text.textSearching;
    try {
      const url = `https://nominatim.openstreetmap.org/search?format=json&limit=1&q=${encodeURIComponent(queryText())}&accept-language=${encodeURIComponent(document.documentElement.lang)}`;
      const results = await (await fetch(url, { referrerPolicy })).json();
      if (results.length === 0) {
        status.textContent = text.textNotFound;
        return;
      }
      placeAt(L.latLng(Number(results[0].lat), Number(results[0].lon)), 15);
    } catch {
      status.textContent = text.textNotFound;
    }
  });

  picker.querySelector("[data-place-clear]").addEventListener("click", () => {
    if (marker) {
      marker.remove();
      marker = null;
    }
    value.value = "";
    show(false);
  });
});
