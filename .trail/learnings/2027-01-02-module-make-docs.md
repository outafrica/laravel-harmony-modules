# Docs for module:make in Rust and Go main apps

- Part 6 of `module:make` in Rust and Go main apps: the two main-app guides have a "Make a module" section and now add the generated list (`modules::modules()`, `allModules()...`) instead of listing modules by hand; "Create a module" has "Write a module in Rust or Go"; the `module:make` reference has the `--lang` row and "In a Rust or Go app"; the PHP-companion guide uses `module:make --lang=php`.
- `--lang` was missing from the `module:make` reference before this, though PHP has had it since modules in Rust and Go came in.
- No CI job builds the docs site. Links were checked by hand against the pages and headings; `npm run build` in `docs/` still needs running where its dependencies are installed.
