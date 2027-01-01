package modules

import (
	"fmt"
	"regexp"
	"strings"
)

// versions are what this project uses, by the keys of PHP's Versions, such as
// laravel-go or laravel-harmony-modules. A package that isn't used has none.
type versions map[string]string

// versionKeys are the keys of each language's manifest.
func versionKeys(language string) []string {
	if language == "rust" {
		return []string{"rust", "laravel-rust", "laravel-harmony-modules", "laravel-harmony"}
	}

	return []string{"go", "laravel-go", "laravel-harmony-modules-go", "laravel-harmony-go"}
}

func crateVersion(name string) *regexp.Regexp {
	return regexp.MustCompile(`(?m)^([ \t]*` + name + `[ \t]*=[ \t]*(?:\{[^}\n]*?\bversion[ \t]*=[ \t]*)?")([^"\n]*)(")`)
}

func goVersion(module string) *regexp.Regexp {
	return regexp.MustCompile(`(?m)^([ \t]*(?:require[ \t]+)?` + regexp.QuoteMeta(module) + `[ \t]+)(v\S+)()`)
}

var (
	versionPatterns = map[string]*regexp.Regexp{
		"rust":                       regexp.MustCompile(`(?m)^([ \t]*rust-version[ \t]*=[ \t]*")([^"\n]*)(")`),
		"laravel-rust":               crateVersion("laravel-rust"),
		"go":                         regexp.MustCompile(`(?m)^(go[ \t]+)(\S+)()`),
		"laravel-go":                 goVersion("go.laravel.com"),
		"laravel-harmony-modules":    crateVersion("laravel-harmony-modules"),
		"laravel-harmony":            crateVersion("laravel-harmony"),
		"laravel-harmony-modules-go": goVersion("github.com/outafrica/laravel-harmony-modules/go"),
		"laravel-harmony-go":         goVersion("github.com/outafrica/laravel-harmony/go"),
	}
	// folderPatterns find a crate taken from a folder, as modules and
	// companions made before 0.5 took these two from vendor.
	folderPatterns = map[string]*regexp.Regexp{
		"laravel-harmony-modules": regexp.MustCompile(`(?m)^([ \t]*laravel-harmony-modules[ \t]*=[ \t]*)\{([^}\n]*)\}`),
		"laravel-harmony":         regexp.MustCompile(`(?m)^([ \t]*laravel-harmony[ \t]*=[ \t]*)\{([^}\n]*)\}`),
	}
	goPackages = map[string]string{
		"laravel-harmony-modules-go": "github.com/outafrica/laravel-harmony-modules/go",
		"laravel-harmony-go":         "github.com/outafrica/laravel-harmony/go",
	}
	versionNames = map[string]string{
		"rust":                       "rust-version",
		"go":                         "go",
		"laravel-go":                 "go.laravel.com",
		"laravel-rust":               "laravel-rust",
		"laravel-harmony-modules":    "laravel-harmony-modules",
		"laravel-harmony":            "laravel-harmony",
		"laravel-harmony-modules-go": "github.com/outafrica/laravel-harmony-modules/go",
		"laravel-harmony-go":         "github.com/outafrica/laravel-harmony/go",
	}
	pathKey    = regexp.MustCompile(`\bpath[ \t]*=`)
	versionKey = regexp.MustCompile(`\bversion[ \t]*=`)
	pathValue  = regexp.MustCompile(`\bpath[ \t]*=[ \t]*"[^"\n]*"`)
	cargoRange = regexp.MustCompile(`^\^?(\d+)(?:\.(\d+))?(?:\.\d+)?$`)
)

// isPackage says whether a key is this package's or laravel-harmony's.
func isPackage(key string) bool { return strings.HasPrefix(key, "laravel-harmony") }

// unchecked keys are written but never checked: Go builds one version of
// each package.
func unchecked(key string) bool { _, ok := goPackages[key]; return ok }

// cargoRangeOf is the range of a Cargo requirement written as a plain or caret
// version: 0.3 for 0.3.x, 1 for 1.x. It is "" for any other requirement.
func cargoRangeOf(requirement string) string {
	m := cargoRange.FindStringSubmatch(strings.TrimSpace(requirement))
	if m == nil {
		return ""
	}
	if m[1] == "0" && m[2] != "" {
		return "0." + m[2]
	}

	return m[1]
}

// readVersion is the first version a manifest asks for under a key.
func readVersion(key, manifest string) string {
	if m := versionPatterns[key].FindStringSubmatch(manifest); m != nil {
		return m[2]
	}

	return ""
}

func (v versions) matches(key, version string) bool {
	if key == "laravel-rust" || key == "laravel-harmony-modules" || key == "laravel-harmony" {
		wanted := cargoRangeOf(v[key])

		return wanted != "" && cargoRangeOf(version) == wanted
	}

	return version == v[key]
}

func takesAFolder(inside string) bool {
	return pathKey.MatchString(inside) && !versionKey.MatchString(inside)
}

// differences are what a manifest asks for that isn't this project's, as
// PHP's Versions::differences() words them.
func (v versions) differences(language, manifest string, source func(key string) string) []string {
	var lines []string
	for _, key := range versionKeys(language) {
		if unchecked(key) || v[key] == "" {
			continue
		}
		for _, m := range versionPatterns[key].FindAllStringSubmatch(manifest, -1) {
			if !v.matches(key, m[2]) {
				lines = append(lines, fmt.Sprintf("asks for %s %s, but this project uses %s (%s).", versionNames[key], m[2], v[key], source(key)))
			}
		}
		if folder, ok := folderPatterns[key]; ok {
			for _, m := range folder.FindAllStringSubmatch(manifest, -1) {
				if takesAFolder(m[2]) {
					lines = append(lines, fmt.Sprintf("takes %s from a folder, but this project uses version %s from crates.io.", versionNames[key], v[key]))
				}
			}
		}
	}

	return lines
}

// packages is the manifest with this project's versions of this package and
// laravel-harmony, as PHP's Versions::packages() writes them. The other
// versions stay.
func (v versions) packages(language, manifest string) string {
	for _, key := range versionKeys(language) {
		version := v[key]
		if !isPackage(key) || version == "" {
			continue
		}
		if folder, ok := folderPatterns[key]; ok {
			manifest = replaceAllSubmatch(folder, manifest, func(m []string) string {
				if !takesAFolder(m[2]) {
					return m[0]
				}
				wanted := `version = "` + version + `"`
				inside := strings.TrimSpace(pathValue.ReplaceAllLiteralString(m[2], wanted))
				if inside == wanted {
					return m[1] + `"` + version + `"`
				}

				return m[1] + "{ " + inside + " }"
			})
		}
		if module, ok := goPackages[key]; ok {
			// The replace lines into vendor that companions and modules made before 0.5 had.
			vendor := regexp.MustCompile(`(?m)^[ \t]*(?:replace[ \t]+)?` + regexp.QuoteMeta(module) + `(?:[ \t]+v\S+)?[ \t]+=>[ \t]+\S*vendor/outafrica/[\w-]+/go[ \t]*\n?`)
			manifest = vendor.ReplaceAllLiteralString(manifest, "")
		}
		manifest = replaceAllSubmatch(versionPatterns[key], manifest, func(m []string) string { return m[1] + version + m[3] })
	}

	return manifest
}

// replaceAllSubmatch is preg_replace_callback: each match, with its groups.
func replaceAllSubmatch(pattern *regexp.Regexp, content string, replace func([]string) string) string {
	var b strings.Builder
	last := 0
	for _, index := range pattern.FindAllStringSubmatchIndex(content, -1) {
		groups := make([]string, len(index)/2)
		for i := range groups {
			if index[2*i] >= 0 {
				groups[i] = content[index[2*i]:index[2*i+1]]
			}
		}
		b.WriteString(content[last:index[0]])
		b.WriteString(replace(groups))
		last = index[1]
	}
	b.WriteString(content[last:])

	return b.String()
}

// The marks in a Cargo.toml between which its modules are listed.
const (
	listStart = "# Your modules. module:make and module:delete keep the lines up to the end mark."
	listEnd   = "# End of your modules."
)

// cargoList finds the modules in a Cargo.toml: the start and end of what is
// between the marks.
func cargoList(content string) (int, int, bool) {
	start := strings.Index(content, listStart+"\n")
	if start < 0 {
		return 0, 0, false
	}
	start += len(listStart) + 1
	end := strings.Index(content[start:], listEnd)
	if end < 0 {
		return 0, 0, false
	}

	return start, start + end, true
}

var (
	// ourGoLines are the lines of a companion's go.mod that module:make
	// writes: the modules, by their path modules/<name>, and laravel-harmony.
	ourGoLines = regexp.MustCompile(`(?m)^\s*(?:require\s+|replace\s+)?(?:modules/\w+ (?:v0\.0\.0|=>)|github\.com/outafrica/laravel-harmony/go v\S+\s*$).*\n?`)
	// moduleGoLines are only the modules: the lines module:make writes in a
	// main app's own go.mod, where laravel-harmony is the app's own.
	moduleGoLines  = regexp.MustCompile(`(?m)^\s*(?:require\s+|replace\s+)?modules/\w+ (?:v0\.0\.0|=>).*\n?`)
	oldLaravelGoLn = regexp.MustCompile(`(?m)^[ \t]*(?:// No release of Laravel Go has Down yet|(?:replace[ \t]+)?go\.laravel\.com => github\.com/outafrica/go-framework ).*\n`)
)

// companionGoMod is a companion's go.mod with these lines for its modules, as
// PHP's CompanionGenerator::goMod() writes it.
func companionGoMod(content string, v versions, login, modules string) string {
	content = v.packages("go", content)
	content = strings.TrimRight(ourGoLines.ReplaceAllLiteralString(content, ""), " \t\n\r\x00\x0B") + "\n"
	content = oldLaravelGoLn.ReplaceAllLiteralString(content, "")

	return content + login + modules
}

// rootGoMod is a main app's own go.mod with these lines for its modules.
// Nothing else in it changes.
func rootGoMod(content, modules string) string {
	return strings.TrimRight(moduleGoLines.ReplaceAllLiteralString(content, ""), " \t\n\r\x00\x0B") + "\n" + modules
}
