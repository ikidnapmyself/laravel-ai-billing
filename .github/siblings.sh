#!/usr/bin/env bash
# Swaps the local path repositories for the siblings' releases on Packagist, or with SIBLINGS=main for their main branches.
set -euo pipefail

composer config --unset repositories.cost-tracker
composer config --unset repositories.ledger

if [ "${SIBLINGS:-tagged}" = main ]; then
  composer config repositories.cost-tracker vcs https://github.com/ikidnapmyself/laravel-ai-cost-tracker
  composer config repositories.ledger vcs https://github.com/ikidnapmyself/laravel-double-entry-ledger
  composer require --no-update \
    "ikidnapmyself/laravel-ai-cost-tracker:dev-main as 0.2.0" \
    "ikidnapmyself/laravel-double-entry-ledger:dev-main as 0.4.0"
fi
