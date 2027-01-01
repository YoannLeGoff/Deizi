// Town of "Mon compte" (mileage expenses): once the postcode is typed, offers its towns in the town
// field. Without this script, or when the service does not answer, the town is typed freely; the
// server checks it in every case.
document.addEventListener("DOMContentLoaded", () => {
  const postcode = document.querySelector("[data-mileage-postcode]");
  if (!postcode) {
    return;
  }
  const city = document.querySelector("[data-mileage-city]");
  const list = document.getElementById(city.getAttribute("list"));
  const status = document.querySelector("[data-mileage-city-status]");
  let asked = "";

  const load = async (fill) => {
    const code = postcode.value.trim();
    if (!/^\d{5}$/.test(code) || code === asked) {
      return;
    }
    asked = code;
    list.replaceChildren();
    status.textContent = "";
    try {
      const response = await fetch(`mileage-city.php?cp=${code}`);
      if (!response.ok) {
        throw new Error(String(response.status));
      }
      const names = await response.json();
      if (code !== asked) {
        return;
      }
      list.replaceChildren(...names.map((name) => new Option(name, name)));
      if (names.length === 0) {
        status.textContent = status.dataset.textUnknown;
      } else if (names.length > 1) {
        status.textContent = `${status.dataset.textChoose} ${names.join(", ")}`;
      }
      if (fill) {
        // Another postcode: the former town no longer applies.
        city.value = names.length === 1 ? names[0] : names.includes(city.value) ? city.value : "";
      }
    } catch {
      if (code === asked) {
        asked = "";
        status.textContent = status.dataset.textUnavailable;
      }
    }
  };
  postcode.addEventListener("input", () => load(true));
  city.addEventListener("focus", () => load(false));
});
