//! What the generator writes with: the stubs, as PHP's `Stub` fills them, the names Laravel's `Str`
//! makes from a module's name, and `resources/generator.json`, which PHP writes.
//!
//! The stubs and `generator.json` are copies that `scripts/sync-stubs.sh` makes, so that this crate
//! writes the same files as PHP's `module:make`. The e2e comparison checks that it does.

use std::collections::BTreeMap;
use std::sync::OnceLock;

use regex::Regex;

/// A stub by its path under `src/Commands/stubs`, such as `rust/cargo`.
pub(crate) fn stub(path: &str) -> &'static str {
    macro_rules! stubs {
        ($($path:literal),* $(,)?) => {
            match path {
                $($path => include_str!(concat!("../../stubs/", $path, ".stub")),)*
                other => panic!("there's no stub {other}"),
            }
        };
    }
    stubs!(
        "language-json",
        "vite",
        "assets/js/app",
        "assets/sass/app",
        "rust/build",
        "rust/cargo",
        "rust/lib",
        "rust/lib-plain",
        "rust/migration",
        "rust/migration-alter",
        "rust/migration-drop",
        "rust/migration-plain",
        "rust/seeders",
        "go/migration-alter",
        "go/migration-create",
        "go/migration-drop",
        "go/migration-plain",
        "go/migrations",
        "go/mod",
        "go/module",
        "go/module-plain",
        "go/seeders",
        "companion/go/gitignore",
        "companion/go/main",
        "companion/go/mod",
        "companion/go/modules",
        "companion/go/modules-login",
        "companion/rust/cargo",
        "companion/rust/gitignore",
        "companion/rust/main",
        "companion/rust/modules",
        "companion/rust/modules-login",
    )
}

/// Fills a stub as PHP's `Stub::getContents()` does: each `$KEY$` at once, and the first value given
/// for a key wins.
pub(crate) fn render(stub: &str, replaces: &[(&str, String)]) -> String {
    let mut tokens: BTreeMap<String, &str> = BTreeMap::new();
    for (key, value) in replaces {
        tokens.entry(format!("${}$", key.to_uppercase())).or_insert(value);
    }
    let mut output = String::with_capacity(stub.len());
    let mut rest = stub;
    'outer: while let Some(start) = rest.find('$') {
        output.push_str(&rest[..start]);
        rest = &rest[start..];
        // strtr takes the longest token that matches here.
        let mut best: Option<(&String, &&str)> = None;
        for (token, value) in &tokens {
            if rest.starts_with(token.as_str()) && best.is_none_or(|(chosen, _)| token.len() > chosen.len()) {
                best = Some((token, value));
            }
        }
        if let Some((token, value)) = best {
            output.push_str(value);
            rest = &rest[token.len()..];
            continue 'outer;
        }
        output.push('$');
        rest = &rest[1..];
    }
    output.push_str(rest);
    output
}

/// What PHP's `resources/generator.json` holds.
pub(crate) struct Data {
    pub(crate) versions: BTreeMap<String, String>,
    pub(crate) go_reserved: Vec<String>,
    uninflected: Regex,
    irregular: BTreeMap<String, String>,
    rules: Vec<(Regex, String, Option<Regex>)>,
}

pub(crate) fn data() -> &'static Data {
    static DATA: OnceLock<Data> = OnceLock::new();
    DATA.get_or_init(|| {
        let json: serde_json::Value =
            serde_json::from_str(include_str!("../../stubs/generator.json")).expect("generator.json is JSON");
        let strings = |value: &serde_json::Value| -> Vec<String> {
            value
                .as_array()
                .into_iter()
                .flatten()
                .filter_map(|item| item.as_str().map(str::to_owned))
                .collect()
        };
        let regex = |pattern: &str| Regex::new(&format!("(?i){pattern}")).expect("generator.json has a valid pattern");
        let singular = &json["singular"];
        Data {
            versions: json["versions"]
                .as_object()
                .into_iter()
                .flatten()
                .map(|(key, value)| (key.clone(), value.as_str().unwrap_or_default().to_owned()))
                .collect(),
            go_reserved: strings(&json["go_reserved"]),
            uninflected: regex(&format!("^(?:{})$", strings(&singular["uninflected"]).join("|"))),
            irregular: singular["irregular"]
                .as_object()
                .into_iter()
                .flatten()
                .map(|(key, value)| (key.clone(), value.as_str().unwrap_or_default().to_owned()))
                .collect(),
            rules: singular["rules"]
                .as_array()
                .into_iter()
                .flatten()
                .map(|rule| {
                    (
                        regex(rule["pattern"].as_str().unwrap_or_default()),
                        rule["replacement"].as_str().unwrap_or_default().to_owned(),
                        rule["unless"].as_str().map(regex),
                    )
                })
                .collect(),
        }
    })
}

/// Laravel's `Str::singular()`: Doctrine Inflector's English rules, then the case of the word.
pub(crate) fn singular(word: &str) -> String {
    let data = data();
    let singular = if word.is_empty() || data.uninflected.is_match(word) {
        word.to_owned()
    } else if let Some(to) = data.irregular.get(&word.to_lowercase()) {
        // Doctrine keeps only an upper-case first letter.
        let upper = word.as_bytes()[0] != word.to_lowercase().as_bytes()[0];
        if upper { ucfirst(to) } else { to.clone() }
    } else {
        data.rules
            .iter()
            .find(|(pattern, _, unless)| {
                pattern.is_match(word) && !unless.as_ref().is_some_and(|unless| unless.is_match(word))
            })
            .map_or_else(
                || word.to_owned(),
                |(pattern, to, _)| pattern.replace_all(word, to.as_str()).into_owned(),
            )
    };
    match_case(&singular, word)
}

/// Laravel's `Pluralizer::matchCase()`: the case of the original, when it is all lower, all upper,
/// with the first letter upper, or with each word's first letter upper.
fn match_case(value: &str, comparison: &str) -> String {
    let cases: [fn(&str) -> String; 4] = [str::to_lowercase, str::to_uppercase, ucfirst, ucwords];
    for case in cases {
        if case(comparison) == comparison {
            return case(value);
        }
    }
    value.to_owned()
}

fn ucfirst(value: &str) -> String {
    let mut chars = value.chars();
    chars
        .next()
        .map_or_else(String::new, |first| first.to_uppercase().chain(chars).collect())
}

/// PHP's `ucwords()`: the first letter after each space, tab or line break.
fn ucwords(value: &str) -> String {
    let mut output = String::with_capacity(value.len());
    let mut start = true;
    for char in value.chars() {
        if start {
            output.extend(char.to_uppercase());
        } else {
            output.push(char);
        }
        start = matches!(char, ' ' | '\t' | '\r' | '\n' | '\x0c' | '\x0b');
    }
    output
}

/// Laravel's `Str::studly()`: words split at `-`, `_` and spaces, each with an upper-case first letter.
pub(crate) fn studly(value: &str) -> String {
    value.replace(['-', '_'], " ").split_whitespace().map(ucfirst).collect()
}

/// Laravel's `Str::camel()`.
pub(crate) fn camel(value: &str) -> String {
    let studly = studly(value);
    let mut chars = studly.chars();
    chars
        .next()
        .map_or_else(String::new, |first| first.to_lowercase().chain(chars).collect())
}

/// Laravel's `Str::snake()`: a `_` before each upper-case letter that follows another character.
pub(crate) fn snake(value: &str) -> String {
    if !value.is_empty() && value.chars().all(|char| char.is_ascii_lowercase()) {
        return value.to_owned();
    }
    let value: String = ucwords(value).split_whitespace().collect();
    let chars: Vec<char> = value.chars().collect();
    let mut output = String::with_capacity(value.len() + 4);
    for (index, char) in chars.iter().enumerate() {
        output.push(*char);
        if chars.get(index + 1).is_some_and(char::is_ascii_uppercase) {
            output.push('_');
        }
    }
    output.to_lowercase()
}

/// The Go package of a module: its name in lower case, with `module` after a name Go reserves.
pub(crate) fn go_package(name: &str) -> String {
    let package = name.to_lowercase();
    if data().go_reserved.contains(&package) {
        format!("{package}module")
    } else {
        package
    }
}

/// PHP's `date('Y_m_d_His')`, in local time, for the name of a module's first migration.
pub(crate) fn timestamp() -> String {
    let seconds = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map_or(0, |since| since.as_secs());
    let seconds = libc::time_t::try_from(seconds).unwrap_or_default();
    // SAFETY: localtime_r only writes the struct it is given.
    let mut time: libc::tm = unsafe { std::mem::zeroed() };
    unsafe { libc::localtime_r(&raw const seconds, &raw mut time) };
    format!(
        "{:04}_{:02}_{:02}_{:02}{:02}{:02}",
        time.tm_year + 1900,
        time.tm_mon + 1,
        time.tm_mday,
        time.tm_hour,
        time.tm_min,
        time.tm_sec
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn render_fills_each_token_once_and_the_first_value_wins() {
        let replaces = [
            ("name", "Blog".to_owned()),
            ("lower_name", "blog".to_owned()),
            ("name", "Other".to_owned()),
            ("lower", "$NAME$".to_owned()),
        ];
        assert_eq!(
            render("$NAME$ $LOWER_NAME$ $LOWER$ $UNKNOWN$ $", &replaces),
            "Blog blog $NAME$ $UNKNOWN$ $"
        );
    }

    #[test]
    fn singular_is_laravels() {
        // What Laravel's Str::singular() gives for each.
        for (plural, expected) in [
            ("Payments", "Payment"),
            ("Blog", "Blog"),
            ("Comments", "Comment"),
            ("Refunds", "Refund"),
            ("Categories", "Category"),
            ("Statuses", "Status"),
            ("People", "Person"),
            ("Children", "Child"),
            ("Media", "Medium"),
            ("News", "News"),
            ("Addresses", "Address"),
            ("Boxes", "Box"),
            ("Wolves", "Wolf"),
            ("Series", "Series"),
            ("Criteria", "Criterion"),
            ("Regatta", "Regatta"),
            ("Data", "Data"),
            ("Type", "Type"),
            ("BlogPosts", "BlogPost"),
            ("PAYMENTS", "PAYMENT"),
            ("payments", "payment"),
            ("Sheep", "Sheep"),
            ("Quizzes", "Quiz"),
            ("Matrices", "Matrix"),
            ("Analyses", "Analysis"),
            ("Mice", "Mouse"),
            ("Heroes", "Hero"),
            ("Knives", "Knife"),
            ("Movies", "Movie"),
            ("Buses", "Bus"),
            ("Octopi", "Octopi"),
            ("Taxa", "Taxon"),
            ("Bureaus", "Bureau"),
            ("Shoes", "Shoe"),
            ("Aliases", "Alias"),
        ] {
            assert_eq!(singular(plural), expected, "{plural}");
        }
    }

    #[test]
    fn names_are_laravels() {
        assert_eq!(studly("blog-posts"), "BlogPosts");
        assert_eq!(studly("blog_posts and more"), "BlogPostsAndMore");
        assert_eq!(snake("BlogPost"), "blog_post");
        assert_eq!(snake("blog"), "blog");
        assert_eq!(snake("HTTPClient"), "h_t_t_p_client");
        assert_eq!(camel("create_blog_items_table"), "createBlogItemsTable");
        assert_eq!(go_package("Type"), "typemodule");
        assert_eq!(go_package("Blog"), "blog");
    }

    #[test]
    fn the_timestamp_is_phps() {
        let stamp = timestamp();
        assert_eq!(stamp.len(), 17, "{stamp}");
        assert!(
            Regex::new(r"^\d{4}_\d\d_\d\d_\d{6}$").unwrap().is_match(&stamp),
            "{stamp}"
        );
    }
}
