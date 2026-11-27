#!/usr/bin/env bash

################################################################################
# Update working copy.
################################################################################

composer install
pnpm install
drush deploy -y
bash misc/phpstorm-metadata.sh