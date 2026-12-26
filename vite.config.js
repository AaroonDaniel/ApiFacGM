import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
    plugins: [
        laravel({
            input: [
                "resources/css/app.css",
                "resources/js/app.js",
                "resources/css/panel-configuracion.css",
                "resources/js/panel-configuracion.js",
                "resources/css/test-factura.css",
                "resources/js/test-factura.js",
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
