#!/usr/bin/env bash

################################################################################
# Build or develop the frontend.
################################################################################

show_help() {
    echo "Usage: $0 [-h] [-core] [-all]"
    echo "After build or dev you should run \`drush cr\` to clear the cache."
    echo "Options:"
    echo "  -h, --help     Show this help message"
    echo "  -b, --build    Build the frontend"
    echo "  -d, --dev      Run frontend in dev mode"
}

build() {
    # CI=1 disables interactive prompts
    CI=1 pnpm install && pnpm run -r build
}

dev() {
    CI=1 pnpm install && pnpm run -r dev
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        -h|--help)
            show_help
            exit 0
            ;;
        -b|--build)
            build
            exit 0
            ;;
        -d|--dev)
            dev
            exit 0
            ;;
        *)
            build
            exit 1
            ;;
    esac
    shift
done
