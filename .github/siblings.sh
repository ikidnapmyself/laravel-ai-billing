#!/usr/bin/env bash
# Swaps the local path repositories for the siblings' GitHub repositories, at the branches CI names.
set -euo pipefail

composer config --unset repositories.cost-tracker
composer config --unset repositories.ledger
composer config repositories.cost-tracker vcs https://github.com/ikidnapmyself/laravel-ai-cost-tracker
composer config repositories.ledger vcs https://github.com/ikidnapmyself/laravel-double-entry-ledger
composer require --no-update \
  "ikidnapmyself/laravel-ai-cost-tracker:dev-${COST_TRACKER_REF:-main} as 0.1.0" \
  "ikidnapmyself/laravel-double-entry-ledger:dev-${LEDGER_REF:-main} as 0.1.0"
