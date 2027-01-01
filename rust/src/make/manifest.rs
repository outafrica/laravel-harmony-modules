//! The versions in `Cargo.toml` and `go.mod` files, as PHP's `Versions` reads and writes them, and the
//! lines of a companion's manifest that list its modules.

use std::collections::BTreeMap;
use std::sync::LazyLock;

use regex::{Captures, Regex};

/// The versions this project uses, by the keys of PHP's `Versions`, such as `laravel-rust` or
/// `laravel-harmony-modules-go`. A package that isn't used has none.
#[derive(Clone, Debug, Default)]
pub(crate) struct Versions(pub(crate) BTreeMap<String, String>);

/// The keys of each language's manifest.
fn keys(language: &str) -> &'static [&'static str] {
    match language {
        "rust" => &["rust", "laravel-rust", "laravel-harmony-modules", "laravel-harmony"],
        _ => &["go", "laravel-go", "laravel-harmony-modules-go", "laravel-harmony-go"],
    }
}

/// Go builds one version of each package, so these are written but never checked.
const UNCHECKED: [&str; 2] = ["laravel-harmony-modules-go", "laravel-harmony-go"];

/// The keys of this package and laravel-harmony.
const PACKAGES: [&str; 4] = [
    "laravel-harmony-modules",
    "laravel-harmony-modules-go",
    "laravel-harmony",
    "laravel-harmony-go",
];

fn pattern(key: &str) -> &'static Regex {
    static PATTERNS: LazyLock<BTreeMap<&str, Regex>> = LazyLock::new(|| {
        let crate_pattern = |name: &str| {
            format!(r#"(?m)^([ \t]*{name}[ \t]*=[ \t]*(?:\{{[^}}\n]*?\bversion[ \t]*=[ \t]*)?")([^"\n]*)(")"#)
        };
        let go_pattern = |module: &str| {
            format!(
                r"(?m)^([ \t]*(?:require[ \t]+)?{}[ \t]+)(v\S+)()",
                regex::escape(module)
            )
        };
        [
            (
                "rust",
                r#"(?m)^([ \t]*rust-version[ \t]*=[ \t]*")([^"\n]*)(")"#.to_owned(),
            ),
            ("laravel-rust", crate_pattern("laravel-rust")),
            ("go", r"(?m)^(go[ \t]+)(\S+)()".to_owned()),
            ("laravel-go", go_pattern("go.laravel.com")),
            ("laravel-harmony-modules", crate_pattern("laravel-harmony-modules")),
            ("laravel-harmony", crate_pattern("laravel-harmony")),
            (
                "laravel-harmony-modules-go",
                go_pattern("github.com/outafrica/laravel-harmony-modules/go"),
            ),
            (
                "laravel-harmony-go",
                go_pattern("github.com/outafrica/laravel-harmony/go"),
            ),
        ]
        .into_iter()
        .map(|(key, pattern)| (key, Regex::new(&pattern).expect("a valid pattern")))
        .collect()
    });
    &PATTERNS[key]
}

/// A crate taken from a folder, as modules and companions made before 0.5 took these two from vendor.
fn folder(key: &str) -> Option<Regex> {
    matches!(key, "laravel-harmony-modules" | "laravel-harmony")
        .then(|| Regex::new(&format!(r"(?m)^([ \t]*{key}[ \t]*=[ \t]*)\{{([^}}\n]*)\}}")).expect("a valid pattern"))
}

static PATH_KEY: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\bpath[ \t]*=").expect("a valid pattern"));
static VERSION_KEY: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\bversion[ \t]*=").expect("a valid pattern"));
static PATH_VALUE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r#"\bpath[ \t]*=[ \t]*"[^"\n]*""#).expect("a valid pattern"));

/// Whether what is inside `{ }` takes the crate from a folder and names no version.
fn takes_a_folder(inside: &str) -> bool {
    PATH_KEY.is_match(inside) && !VERSION_KEY.is_match(inside)
}

fn go_module(key: &str) -> Option<&'static str> {
    match key {
        "laravel-harmony-modules-go" => Some("github.com/outafrica/laravel-harmony-modules/go"),
        "laravel-harmony-go" => Some("github.com/outafrica/laravel-harmony/go"),
        _ => None,
    }
}

fn name(key: &str) -> &'static str {
    match key {
        "rust" => "rust-version",
        "go" => "go",
        "laravel-go" => "go.laravel.com",
        "laravel-rust" => "laravel-rust",
        "laravel-harmony-modules" => "laravel-harmony-modules",
        "laravel-harmony" => "laravel-harmony",
        "laravel-harmony-modules-go" => "github.com/outafrica/laravel-harmony-modules/go",
        _ => "github.com/outafrica/laravel-harmony/go",
    }
}

/// The range of a Cargo requirement written as a plain or caret version: `0.3` for 0.3.x, `1` for 1.x.
pub(crate) fn range(requirement: &str) -> Option<String> {
    static RANGE: LazyLock<Regex> =
        LazyLock::new(|| Regex::new(r"^\^?(\d+)(?:\.(\d+))?(?:\.\d+)?$").expect("a valid pattern"));
    let captures = RANGE.captures(requirement.trim())?;
    Some(match (&captures[1], captures.get(2)) {
        ("0", Some(minor)) => format!("0.{}", minor.as_str()),
        (major, _) => major.to_owned(),
    })
}

/// The first version a manifest asks for under a key.
pub(crate) fn read(key: &str, manifest: &str) -> Option<String> {
    pattern(key).captures(manifest).map(|captures| captures[2].to_owned())
}

impl Versions {
    pub(crate) fn get(&self, key: &str) -> &str {
        self.0.get(key).map_or("", String::as_str)
    }

    fn matches(&self, key: &str, version: &str) -> bool {
        if matches!(key, "laravel-rust" | "laravel-harmony-modules" | "laravel-harmony") {
            let wanted = range(self.get(key));
            return wanted.is_some() && range(version) == wanted;
        }
        version == self.get(key)
    }

    /// What a manifest asks for that isn't this project's: one line for each.
    pub(crate) fn differences(&self, language: &str, manifest: &str, source: &dyn Fn(&str) -> String) -> Vec<String> {
        let mut differences = Vec::new();
        for key in keys(language) {
            if UNCHECKED.contains(key) || self.get(key).is_empty() {
                continue;
            }
            for captures in pattern(key).captures_iter(manifest) {
                if !self.matches(key, &captures[2]) {
                    differences.push(format!(
                        "asks for {} {}, but this project uses {} ({}).",
                        name(key),
                        &captures[2],
                        self.get(key),
                        source(key)
                    ));
                }
            }
            if let Some(folder) = folder(key) {
                for captures in folder.captures_iter(manifest) {
                    if takes_a_folder(&captures[2]) {
                        differences.push(format!(
                            "takes {} from a folder, but this project uses version {} from crates.io.",
                            name(key),
                            self.get(key)
                        ));
                    }
                }
            }
        }
        differences
    }

    /// The manifest with this project's versions of this package and laravel-harmony, as PHP's
    /// `Versions::packages()` writes them. The other versions stay.
    pub(crate) fn packages(&self, language: &str, manifest: &str) -> String {
        let mut manifest = manifest.to_owned();
        for key in keys(language).iter().filter(|key| PACKAGES.contains(key)) {
            let version = self.get(key).to_owned();
            if version.is_empty() {
                continue;
            }
            if let Some(folder) = folder(key) {
                manifest = folder
                    .replace_all(&manifest, |captures: &Captures| {
                        if !takes_a_folder(&captures[2]) {
                            return captures[0].to_owned();
                        }
                        let inside = PATH_VALUE.replace(&captures[2], format!("version = \"{version}\"").as_str());
                        let inside = inside.trim();
                        if inside == format!("version = \"{version}\"") {
                            format!("{}\"{version}\"", &captures[1])
                        } else {
                            format!("{}{{ {inside} }}", &captures[1])
                        }
                    })
                    .into_owned();
            }
            if let Some(module) = go_module(key) {
                // The replace lines into vendor that companions and modules made before 0.5 had.
                let vendor = Regex::new(&format!(
                    r"(?m)^[ \t]*(?:replace[ \t]+)?{}(?:[ \t]+v\S+)?[ \t]+=>[ \t]+\S*vendor/outafrica/[\w-]+/go[ \t]*\n?",
                    regex::escape(module)
                ))
                .expect("a valid pattern");
                manifest = vendor.replace_all(&manifest, "").into_owned();
            }
            manifest = pattern(key)
                .replace_all(&manifest, |captures: &Captures| {
                    format!("{}{version}{}", &captures[1], &captures[3])
                })
                .into_owned();
        }
        manifest
    }
}

/// The marks in a companion's `Cargo.toml` between which its modules are listed.
pub(crate) const LIST_START: &str = "# Your modules. module:make and module:delete keep the lines up to the end mark.";
pub(crate) const LIST_END: &str = "# End of your modules.";

/// Where the modules are in a `Cargo.toml`: the start and end of what is between the marks.
pub(crate) fn list(content: &str) -> Option<(usize, usize)> {
    let start = content.find(&format!("{LIST_START}\n"))? + LIST_START.len() + 1;
    let end = start + content[start..].find(LIST_END)?;
    Some((start, end))
}

/// A companion's `go.mod` with these lines for its modules, as PHP's `CompanionGenerator::goMod()`
/// writes it: Go moves the lines around, so ours are known by their path, `modules/<name>`.
pub(crate) fn go_mod(content: &str, versions: &Versions, login: &str, modules: &str) -> String {
    static OURS: LazyLock<Regex> = LazyLock::new(|| {
        Regex::new(
            r"(?m)^\s*(?:require\s+|replace\s+)?(?:modules/\w+ (?:v0\.0\.0|=>)|github\.com/outafrica/laravel-harmony/go v\S+\s*$).*\n?",
        )
        .expect("a valid pattern")
    });
    static OLD_LARAVEL_GO: LazyLock<Regex> = LazyLock::new(|| {
        Regex::new(r"(?m)^[ \t]*(?://\ No\ release\ of\ Laravel\ Go\ has\ Down\ yet|(?:replace[ \t]+)?go\.laravel\.com\ =>\ github\.com/outafrica/go-framework\ ).*\n")
            .expect("a valid pattern")
    });
    let content = versions.packages("go", content);
    let content = format!("{}\n", OURS.replace_all(&content, "").trim_end());
    let content = OLD_LARAVEL_GO.replace_all(&content, "");
    format!("{content}{login}{modules}")
}

#[cfg(test)]
mod tests {
    use super::*;

    fn versions() -> Versions {
        Versions(
            [
                ("rust", "1.99"),
                ("laravel-rust", "0.7"),
                ("go", "1.27"),
                ("laravel-go", "v0.7.0"),
                ("laravel-harmony-modules", "0.9"),
                ("laravel-harmony-modules-go", "v0.9.0"),
                ("laravel-harmony", "0.3"),
                ("laravel-harmony-go", "v0.3.0"),
            ]
            .into_iter()
            .map(|(key, value)| (key.to_owned(), value.to_owned()))
            .collect(),
        )
    }

    fn source(key: &str) -> String {
        format!("modules.versions.{key}")
    }

    const CARGO: &str = "[package]\nname = \"module-blog\"\nrust-version = \"1.99\"\n\n[dependencies]\nlaravel-harmony-modules = \"0.9\"\nlaravel-rust = { version = \"0.7\", default-features = false, features = [\"database\"] }\nserde = \"1\"\n";
    const GO_MOD: &str = "module modules/blog\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony-modules/go v0.9.0\n\tgo.laravel.com v0.7.0\n)\n";

    #[test]
    fn the_projects_versions_pass() {
        assert!(versions().differences("rust", CARGO, &source).is_empty());
        assert!(versions().differences("go", GO_MOD, &source).is_empty());
        for same in ["\"0.7\"", "\"^0.7\"", "\"0.7.2\"", "\"^0.7.7\""] {
            assert!(
                versions()
                    .differences("rust", &format!("laravel-rust = {same}\n"), &source)
                    .is_empty(),
                "{same}"
            );
        }
    }

    #[test]
    fn another_version_is_reported_as_php_reports_it() {
        let cases = [
            ("rust", CARGO.replace("version = \"0.7\"", "version = \"0.8\""), "asks for laravel-rust 0.8, but this project uses 0.7 (modules.versions.laravel-rust)."),
            ("rust", "laravel-rust = \">=0.3\"".to_owned(), "asks for laravel-rust >=0.3"),
            ("rust", CARGO.replace("1.99", "1.100"), "asks for rust-version 1.100, but this project uses 1.99 (modules.versions.rust)."),
            ("go", GO_MOD.replace("v0.7.0", "v0.8.0"), "asks for go.laravel.com v0.8.0, but this project uses v0.7.0 (modules.versions.laravel-go)."),
            ("go", "go 1.27\n\nrequire go.laravel.com v0.4.1\n".to_owned(), "asks for go.laravel.com v0.4.1"),
            ("go", GO_MOD.replace("go 1.27", "go 1.28"), "asks for go 1.28, but this project uses 1.27 (modules.versions.go)."),
            ("rust", CARGO.replace("\"0.9\"", "\"0.8\""), "asks for laravel-harmony-modules 0.8, but this project uses 0.9"),
            ("rust", CARGO.replace("\"0.9\"", "{ path = \"../../vendor/outafrica/laravel-harmony-modules/rust\" }"), "takes laravel-harmony-modules from a folder, but this project uses version 0.9 from crates.io."),
            ("rust", "laravel-harmony = { path = \"../../vendor/outafrica/laravel-harmony/rust\", features = [\"redis\"] }\n".to_owned(), "takes laravel-harmony from a folder, but this project uses version 0.3 from crates.io."),
        ];
        for (language, manifest, expected) in cases {
            let differences = versions().differences(language, &manifest, &source);
            assert_eq!(differences.len(), 1, "{manifest}: {differences:?}");
            assert!(
                differences[0].starts_with(expected),
                "{} doesn't start with {expected}",
                differences[0]
            );
        }
    }

    #[test]
    fn go_packages_are_not_checked() {
        let manifest = format!(
            "{}require github.com/outafrica/laravel-harmony/go v0.2.0\n",
            GO_MOD.replace("v0.9.0", "v0.8.0")
        );
        assert!(versions().differences("go", &manifest, &source).is_empty());
    }

    #[test]
    fn packages_move_from_vendor_to_their_releases() {
        let cargo = "[dependencies]\nlaravel-harmony-modules = { path = \"../../vendor/outafrica/laravel-harmony-modules/rust\" }\nlaravel-harmony = { path = \"../../vendor/outafrica/laravel-harmony/rust\", features = [\"redis\"] }\nlaravel-harmony-modules-macros = { path = \"x\" }\n";
        let go = "module companion\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony-modules/go v0.0.0\n\tgo.laravel.com v0.7.0\n)\n\nreplace github.com/outafrica/laravel-harmony-modules/go => ../../../vendor/outafrica/laravel-harmony-modules/go\n\nrequire github.com/outafrica/laravel-harmony/go v0.0.0\n\nreplace github.com/outafrica/laravel-harmony/go => ../../../vendor/outafrica/laravel-harmony/go\n";
        assert_eq!(
            versions().packages("rust", cargo),
            "[dependencies]\nlaravel-harmony-modules = \"0.9\"\nlaravel-harmony = { version = \"0.3\", features = [\"redis\"] }\nlaravel-harmony-modules-macros = { path = \"x\" }\n"
        );
        assert_eq!(
            versions().packages("go", go),
            "module companion\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony-modules/go v0.9.0\n\tgo.laravel.com v0.7.0\n)\n\n\nrequire github.com/outafrica/laravel-harmony/go v0.3.0\n\n"
        );
    }

    #[test]
    fn go_mod_keeps_your_lines_and_replaces_ours() {
        let mine = "module companion\n\ngo 1.27\n\nrequire (\n\tgithub.com/mine/package v1.0.0\n\tmodules/blog v0.0.0\n)\n\nreplace (\n\tmodules/blog => ../../Blog\n)\n\nreplace github.com/outafrica/laravel-harmony-modules/go => /home/me/modules/go\n";
        let written = go_mod(
            mine,
            &versions(),
            "",
            "\nrequire modules/comments v0.0.0\n\nreplace modules/comments => ../../Comments\n",
        );
        assert!(written.contains("github.com/mine/package v1.0.0"), "{written}");
        assert!(!written.contains("modules/blog"), "{written}");
        assert!(
            written.contains("replace github.com/outafrica/laravel-harmony-modules/go => /home/me/modules/go"),
            "{written}"
        );
        assert!(
            written.ends_with("\nrequire modules/comments v0.0.0\n\nreplace modules/comments => ../../Comments\n"),
            "{written}"
        );
    }

    #[test]
    fn the_list_is_between_the_marks() {
        let cargo = format!("[dependencies]\n{LIST_START}\nmodule-a = {{ path = \"a\" }}\n{LIST_END}\n");
        let (start, end) = list(&cargo).unwrap();
        assert_eq!(&cargo[start..end], "module-a = { path = \"a\" }\n");
        assert_eq!(list("[dependencies]\n"), None);
    }
}
