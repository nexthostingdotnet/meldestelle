<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
print_unescaped($this->inc('oeffentlich/_kopf', ['titel' => $_['l']->t('Report received')]));
print_unescaped($this->inc('oeffentlich/_danke_inhalt'));
print_unescaped($this->inc('oeffentlich/_fuss'));
