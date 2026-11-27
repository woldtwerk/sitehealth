// Package sdc_islands_esbuild is a FrankenPHP extension exposing esbuild's transform
// API to PHP as sdc_islands_esbuild_transform(string $source, string $options): string.
//
// It runs esbuild in-process (no child process per file). Options and result
// are JSON so the PHP side stays a thin, version-tolerant wrapper; see
// sdc_islands_esbuild.stub.php and \Drupal\asset_pipeline_frankenphp\Esbuild\InProcessEsbuild.
package sdc_islands_esbuild

// #cgo linux CFLAGS: -D_GNU_SOURCE
// #include "sdc_islands_esbuild.h"
import "C"

import (
	"encoding/json"
	"fmt"
	"unsafe"

	"github.com/dunglas/frankenphp"
	"github.com/evanw/esbuild/pkg/api"
)

func init() {
	frankenphp.RegisterExtension(unsafe.Pointer(&C.sdc_islands_esbuild_module_entry))
}

type options struct {
	Loader          string `json:"loader"`
	Target          string `json:"target"`
	Format          string `json:"format"`
	JSXImportSource string `json:"jsxImportSource"`
	Sourcefile      string `json:"sourcefile"`
	TsconfigRaw     string `json:"tsconfigRaw"`
	Minify          bool   `json:"minify"`
	Sourcemap       bool   `json:"sourcemap"`
}

type message struct {
	Text   string `json:"text"`
	File   string `json:"file,omitempty"`
	Line   int    `json:"line,omitempty"`
	Column int    `json:"column,omitempty"`
}

type result struct {
	Code   string    `json:"code"`
	Errors []message `json:"errors,omitempty"`
}

var loaders = map[string]api.Loader{
	"ts":  api.LoaderTS,
	"tsx": api.LoaderTSX,
	"jsx": api.LoaderJSX,
	"js":  api.LoaderJS,
	"css": api.LoaderCSS,
}

var formats = map[string]api.Format{
	"":         api.FormatESModule,
	"esm":      api.FormatESModule,
	"preserve": api.FormatDefault,
}

var targets = map[string]api.Target{
	"es2015": api.ES2015,
	"es2016": api.ES2016,
	"es2017": api.ES2017,
	"es2018": api.ES2018,
	"es2019": api.ES2019,
	"es2020": api.ES2020,
	"es2021": api.ES2021,
	"es2022": api.ES2022,
	"es2023": api.ES2023,
	"es2024": api.ES2024,
	"esnext": api.ESNext,
}

//export go_sdc_islands_esbuild_transform
func go_sdc_islands_esbuild_transform(source *C.zend_string, rawOptions *C.zend_string) *C.zend_string {
	res := transform(
		frankenphp.GoString(unsafe.Pointer(source)),
		frankenphp.GoString(unsafe.Pointer(rawOptions)),
	)
	out, err := json.Marshal(res)
	if err != nil {
		out = []byte(`{"code":"","errors":[{"text":"sdc_islands_esbuild: cannot encode result"}]}`)
	}
	return (*C.zend_string)(frankenphp.PHPString(string(out), false))
}

func failure(format string, args ...any) result {
	return result{Errors: []message{{Text: fmt.Sprintf(format, args...)}}}
}

// transform mirrors the CLI flags BinaryEsbuild.php passes to the esbuild
// binary: --charset=utf8, --format=esm unless format is "preserve" (esbuild's
// default: no import/export conversion), --jsx=automatic only with a
// jsxImportSource, --minify and --sourcemap=inline only when requested.
// Same esbuild version, same output.
func transform(source string, rawOptions string) result {
	var o options
	if err := json.Unmarshal([]byte(rawOptions), &o); err != nil {
		return failure("sdc_islands_esbuild: invalid options: %v", err)
	}
	loader, ok := loaders[o.Loader]
	if !ok {
		return failure("sdc_islands_esbuild: unsupported loader %q", o.Loader)
	}
	target, ok := targets[o.Target]
	if !ok {
		return failure("sdc_islands_esbuild: unsupported target %q", o.Target)
	}
	format, ok := formats[o.Format]
	if !ok {
		return failure("sdc_islands_esbuild: unsupported format %q", o.Format)
	}

	t := api.TransformOptions{
		Loader:      loader,
		Format:      format,
		Target:      target,
		Sourcefile:  o.Sourcefile,
		TsconfigRaw: o.TsconfigRaw,
		Charset:     api.CharsetUTF8,
		LogLevel:    api.LogLevelSilent,
	}
	if o.JSXImportSource != "" {
		t.JSX = api.JSXAutomatic
		t.JSXImportSource = o.JSXImportSource
	}
	if o.Minify {
		t.MinifyWhitespace = true
		t.MinifyIdentifiers = true
		t.MinifySyntax = true
	}
	if o.Sourcemap {
		t.Sourcemap = api.SourceMapInline
	}

	r := api.Transform(source, t)
	if len(r.Errors) > 0 {
		errors := make([]message, 0, len(r.Errors))
		for _, e := range r.Errors {
			m := message{Text: e.Text}
			if e.Location != nil {
				m.File, m.Line, m.Column = e.Location.File, e.Location.Line, e.Location.Column
			}
			errors = append(errors, m)
		}
		return result{Errors: errors}
	}
	return result{Code: string(r.Code)}
}
