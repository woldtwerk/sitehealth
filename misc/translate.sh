#!/usr/bin/env bash

################################################################################
# Import translations.
################################################################################

for file in config/translations/*.po web/themes/custom/*/translations/*.po web/modules/custom/*/translations/*.po web/modules/custom/*/modules/*/translations/*.po; do
  if [ -f "$file" ]; then
    lang=$(basename "$file" .po)
    echo "Importing translation file: $file (language: $lang)"
    vendor/bin/drush locale:import --override="all" --type="customized" "$lang" "$file"
  fi
done
