package blog

import (
	"fmt"
	"io"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/routing"
	"go.laravel.com/vite"
	"go.laravel.com/web"
)

type details struct {
	Title string      `json:"title"`
	File  *web.Upload `json:"file"`
}

func uploads(app *laravel.Registrar) {
	app.API(func(route *routing.Router, _ *config.Config) {
		route.Post("/blog/upload", upload)
		route.Get("/blog/assets", assets)
	})
}

// assets shows the tags of the module's script, from the app's Vite build.
func assets(r *web.Request) *web.Response {
	tags, err := vite.From(r).Tags(r, "Modules/Blog/resources/assets/js/app.js")
	if err != nil {
		return web.Fail(err)
	}

	return web.HTML(string(tags))
}

func upload(r *web.Request) *web.Response {
	form, err := r.Bind[details]()
	if err != nil {
		return web.Fail(err)
	}
	file, err := form.File.Open()
	if err != nil {
		return web.Fail(err)
	}
	defer file.Close()
	content, err := io.ReadAll(file)
	if err != nil {
		return web.Fail(err)
	}
	sum := 0
	for _, part := range content {
		sum += int(part)
	}

	return web.Text(fmt.Sprintf("%s|%s|%d|%d", form.Title, form.File.Name, len(content), sum))
}
