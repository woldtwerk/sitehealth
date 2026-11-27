#!/usr/bin/env bash

################################################################################
# Install.
################################################################################

composer install
bash misc/frontend.sh --build
bash misc/phpstorm-metadata.sh
