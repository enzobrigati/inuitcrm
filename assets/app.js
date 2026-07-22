import "./app.css";

import "htmx.org";
import "htmx.org/dist/ext/hx-alpine-compat.js";
import Alpine from "alpinejs";
import "temporal-polyfill/global";

window.Alpine = Alpine;
Alpine.start();
