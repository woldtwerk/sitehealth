#!/usr/bin/env bash

################################################################################
# Lint php, js, css.
################################################################################

show_help() {
    echo "Usage: $0 [-h]"
    echo "Options:"
    echo "  -h, --help     Show this help message"
    echo "  php            Lint PHP files"
    echo "  phpstan        Analyse PHP files"
    echo "  js             Lint JS files"
    echo "  css            Lint CSS files"
}

php() {
    local dirs=()
    for dir in ./web/modules/custom/ ./web/themes/custom/; do
        [[ -d "$dir" ]] && dirs+=("$dir")
    done
    [[ ${#dirs[@]} -eq 0 ]] && return 0
    ./vendor/bin/phpcs "${dirs[@]}" --standard=./phpcs.xml
}

phpstan() {
    local dirs=()
    for dir in ./web/modules/custom/ ./web/themes/custom/; do
        [[ -d "$dir" ]] && dirs+=("$dir")
    done
    [[ ${#dirs[@]} -eq 0 ]] && return 0
    ./vendor/bin/phpstan analyse "${dirs[@]}" --configuration=./phpstan.neon
}

js() {
    pnpm exec eslint "web/{themes,modules}/custom/**/*.{ts,tsx,mts,js,mjs,vue}" "worker/**/*.ts" --cache --no-error-on-unmatched-pattern
}

css() {
    pnpm exec stylelint "web/themes/custom/**/*.css" --allow-empty-input --ignore-path=.gitignore
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        -h|--help)
            show_help
            exit 0
            ;;
        php)
            php
            exit $?
            ;;
        phpstan)
            phpstan
            exit $?
            ;;
        js)
            js
            exit $?
            ;;
        css)
            css
            exit $?
            ;;
        *)
            exit 1
            ;;
    esac
    shift
done
