package modules

import (
	"embed"
	"encoding/json"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"
	"unicode"
)

// The stubs are copies of PHP's, which scripts/sync-stubs.sh makes, with
// generator.json, which scripts/generator-data.php writes: so module:make
// writes the same files here as PHP's module:make.
//
//go:embed stubs
var stubs embed.FS

// stub returns a stub by its path under src/Commands/stubs, such as go/mod.
func stub(path string) string {
	content, err := stubs.ReadFile("stubs/" + path + ".stub")
	if err != nil {
		panic("modules: there's no stub " + path)
	}

	return string(content)
}

// replace is one $KEY$ of a stub and its value.
type replace struct{ key, value string }

// render fills a stub as PHP's Stub::getContents() does: each $KEY$ at once,
// and the first value given for a key wins.
func render(content string, replaces ...replace) string {
	tokens := map[string]string{}
	for _, r := range replaces {
		token := "$" + strings.ToUpper(r.key) + "$"
		if _, ok := tokens[token]; !ok {
			tokens[token] = r.value
		}
	}
	// strtr takes the longest token that matches first.
	pairs := make([]string, 0, 2*len(tokens))
	keys := make([]string, 0, len(tokens))
	for token := range tokens {
		keys = append(keys, token)
	}
	sort.Slice(keys, func(i, j int) bool {
		return len(keys[i]) > len(keys[j]) || len(keys[i]) == len(keys[j]) && keys[i] < keys[j]
	})
	for _, token := range keys {
		pairs = append(pairs, token, tokens[token])
	}

	return strings.NewReplacer(pairs...).Replace(content)
}

type rule struct {
	pattern, unless *regexp.Regexp
	replacement     string
}

// generatorData is what PHP's resources/generator.json holds.
type generatorData struct {
	versions    map[string]string
	goReserved  []string
	uninflected *regexp.Regexp
	irregular   map[string]string
	rules       []rule
}

var data = sync.OnceValue(func() *generatorData {
	content, err := stubs.ReadFile("stubs/generator.json")
	if err != nil {
		panic(err)
	}
	var file struct {
		Versions   map[string]string `json:"versions"`
		GoReserved []string          `json:"go_reserved"`
		Singular   struct {
			Uninflected []string          `json:"uninflected"`
			Irregular   map[string]string `json:"irregular"`
			Rules       []struct {
				Pattern     string `json:"pattern"`
				Replacement string `json:"replacement"`
				Unless      string `json:"unless"`
			} `json:"rules"`
		} `json:"singular"`
	}
	if err := json.Unmarshal(content, &file); err != nil {
		panic(err)
	}
	d := &generatorData{
		versions:    file.Versions,
		goReserved:  file.GoReserved,
		uninflected: regexp.MustCompile("(?i)^(?:" + strings.Join(file.Singular.Uninflected, "|") + ")$"),
		irregular:   file.Singular.Irregular,
	}
	for _, r := range file.Singular.Rules {
		compiled := rule{pattern: regexp.MustCompile("(?i)" + r.Pattern), replacement: r.Replacement}
		if r.Unless != "" {
			compiled.unless = regexp.MustCompile("(?i)" + r.Unless)
		}
		d.rules = append(d.rules, compiled)
	}

	return d
})

// singular is Laravel's Str::singular(): Doctrine Inflector's English rules,
// then the case of the word.
func singular(word string) string {
	d := data()
	result := word
	if word != "" && !d.uninflected.MatchString(word) {
		if to, ok := d.irregular[strings.ToLower(word)]; ok {
			// Doctrine keeps only an upper-case first letter.
			result = to
			if word[0] != strings.ToLower(word)[0] {
				result = ucfirst(to)
			}
		} else {
			for _, r := range d.rules {
				if r.pattern.MatchString(word) && (r.unless == nil || !r.unless.MatchString(word)) {
					result = r.pattern.ReplaceAllString(word, r.replacement)

					break
				}
			}
		}
	}

	return matchCase(result, word)
}

// matchCase is Laravel's Pluralizer::matchCase(): the case of the original,
// when it is all lower, all upper, with the first letter upper, or with each
// word's first letter upper.
func matchCase(value, comparison string) string {
	for _, f := range []func(string) string{strings.ToLower, strings.ToUpper, ucfirst, ucwords} {
		if f(comparison) == comparison {
			return f(value)
		}
	}

	return value
}

func ucfirst(value string) string {
	for i, r := range value {
		return string(unicode.ToUpper(r)) + value[i+len(string(r)):]
	}

	return value
}

// ucwords is PHP's ucwords(): the first letter after each space, tab or line
// break.
func ucwords(value string) string {
	var b strings.Builder
	start := true
	for _, r := range value {
		if start {
			b.WriteRune(unicode.ToUpper(r))
		} else {
			b.WriteRune(r)
		}
		start = strings.ContainsRune(" \t\r\n\f\v", r)
	}

	return b.String()
}

// studly is Laravel's Str::studly(): words split at -, _ and spaces, each
// with an upper-case first letter.
func studly(value string) string {
	var b strings.Builder
	for _, word := range strings.Fields(strings.NewReplacer("-", " ", "_", " ").Replace(value)) {
		b.WriteString(ucfirst(word))
	}

	return b.String()
}

// camel is Laravel's Str::camel().
func camel(value string) string {
	s := studly(value)
	for i, r := range s {
		return string(unicode.ToLower(r)) + s[i+len(string(r)):]
	}

	return s
}

var lowerOnly = regexp.MustCompile(`^[a-z]+$`)

// snake is Laravel's Str::snake(): a _ before each upper-case letter that
// follows another character.
func snake(value string) string {
	if lowerOnly.MatchString(value) {
		return value
	}
	runes := []rune(strings.Join(strings.Fields(ucwords(value)), ""))
	var b strings.Builder
	for i, r := range runes {
		b.WriteRune(r)
		if i+1 < len(runes) && runes[i+1] >= 'A' && runes[i+1] <= 'Z' {
			b.WriteByte('_')
		}
	}

	return strings.ToLower(b.String())
}

// goPackage is the Go package of a module: its name in lower case, with
// module after a name Go reserves.
func goPackage(name string) string {
	pkg := strings.ToLower(name)
	for _, reserved := range data().goReserved {
		if pkg == reserved {
			return pkg + "module"
		}
	}

	return pkg
}

// timestamp is PHP's date('Y_m_d_His'), for the name of a module's first
// migration.
func timestamp() string { return time.Now().Format("2006_01_02_150405") }
