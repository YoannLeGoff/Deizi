// Mileage expenses: towns of a postcode ("Mes frais kilométriques", declaration) and saving of the declaration
// as it is filled in. Without this script, both pages work with their buttons; the server checks
// everything in every case.
document.addEventListener("DOMContentLoaded", () => {
  document.querySelectorAll("[data-mileage-postcode]").forEach(offerTowns);
  const form = document.querySelector("[data-mileage-form]");
  if (form) {
    saveAsTyped(form);
  }

  // Once the postcode is typed, offers its towns. When the service does not answer, the town is
  // typed freely.
  function offerTowns(postcode) {
    const scope = postcode.closest("[data-mileage-town]") ?? document;
    const city = scope.querySelector("[data-mileage-city]");
    const list = document.getElementById(city.getAttribute("list"));
    const status = scope.querySelector("[data-mileage-city-status]");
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
          city.dispatchEvent(new Event("change", { bubbles: true }));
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
  }

  function saveAsTyped(declaration) {
    const status = declaration.querySelector("[data-mileage-status]");
    const field = (name, root = declaration) => root.querySelector(`[name="${name}"]`);
    const seen = () => `${field("seen_amount").value}/${field("seen_distance").value}`;
    const tripOf = (name) => /^trips\[([^\]]+)\]/.exec(name)?.[1];
    // Trips changed since they were last saved: the only ones sent.
    const changed = new Set();
    let running = null;

    const send = async (ids) => {
      const body = new FormData();
      for (const name of ["csrf_token", "year", "revision"]) {
        body.append(name, field(name).value);
      }
      body.append("action", "save");
      for (const element of declaration.elements) {
        if (ids.includes(tripOf(element.name)) && (element.type !== "radio" || element.checked)) {
          body.append(element.name, element.value);
        }
      }
      body.append("complete", "1");
      const response = await fetch(declaration.getAttribute("action"), { method: "POST", body });
      const page = new DOMParser().parseFromString(await response.text(), "text/html");
      const updated = page.querySelector("[data-mileage-form]");
      const message = page.querySelector(".flash-message");
      if (!response.ok || !updated || Number(field("revision", updated).value) !== Number(field("revision").value) + 1) {
        // Nothing was saved: session ended, or declaration changed elsewhere.
        throw new Error(message?.textContent.trim() || status.dataset.textFailed);
      }
      field("revision").value = field("revision", updated).value;
      declaration.querySelectorAll("[data-mileage-live]").forEach((node) => {
        node.replaceChildren(...(updated.querySelector(`#${CSS.escape(node.id)}`)?.childNodes ?? []));
      });
      declaration.querySelectorAll(".mileage-correct").forEach((node) => {
        node.open ||= updated.querySelector(`#${CSS.escape(node.id)}`)?.open ?? false;
      });
      status.textContent = message?.textContent.trim() ?? "";
    };
    const run = async () => {
      while (changed.size > 0) {
        const ids = [...changed];
        changed.clear();
        status.textContent = status.dataset.textSaving;
        try {
          await send(ids);
        } catch (error) {
          ids.forEach((id) => changed.add(id));
          status.textContent = error instanceof TypeError ? status.dataset.textFailed : error.message;
          return false;
        }
      }
      return true;
    };
    const save = () => {
      running ??= run().finally(() => {
        running = null;
      });
      return running;
    };

    declaration.addEventListener("change", (event) => {
      const trip = event.target.closest("[data-mileage-trip]");
      if (!trip) {
        return;
      }
      if (event.target.type === "radio") {
        // Another mode, another arrival: the former correction no longer applies.
        trip.querySelectorAll("[data-mileage-correction]").forEach((input) => {
          input.value = "";
        });
      }
      changed.add(trip.dataset.mileageTrip);
      // A town being typed waits for its other half.
      const [postcode, city] = ["postcode", "city"].map((part) => trip.querySelector(`[data-mileage-${part}]`).value.trim());
      if ((postcode === "") === (city === "")) {
        save();
      }
    });
    declaration.addEventListener("submit", async (event) => {
      const button = event.submitter;
      if (button?.value === "delete_draft" || (changed.size === 0 && !running)) {
        return;
      }
      event.preventDefault();
      const before = seen();
      if (!(await save()) || button?.value !== "submit") {
        return;
      }
      if (seen() === before) {
        declaration.requestSubmit(button);
      } else {
        // The waiver must be about the total on the screen.
        status.textContent = status.dataset.textChanged;
      }
    });
    // Everything is saved already: the trips would only make the request longer.
    declaration.addEventListener("formdata", (event) => {
      for (const name of [...event.formData.keys()]) {
        if (tripOf(name) !== undefined) {
          event.formData.delete(name);
        }
      }
    });
  }
});
