package modules

import "testing"

func TestTheLongestAddressWins(t *testing.T) {
	f := &Forward{routes: map[string]route{
		"auth":       {module: "Auth"},
		"auth/login": {module: "Login"},
		"api/auth":   {module: "Auth"},
		"admin/blog": {module: "Blog"},
	}}
	for path, want := range map[string]string{
		"/auth/login":            "Login",
		"/auth/login/":           "Login",
		"/auth/login/two-factor": "Login",
		"/auth/logout":           "Auth",
		"/auth":                  "Auth",
		"/api/auth/user":         "Auth",
		"/admin/blog/posts":      "Blog",
		"/admin":                 "",
		"/authors":               "",
		"/":                      "",
		"":                       "",
	} {
		found, ok := f.find(path)
		if ok != (want != "") || found.module != want {
			t.Errorf("find(%q) = %q, %v; want %q", path, found.module, ok, want)
		}
	}
}
