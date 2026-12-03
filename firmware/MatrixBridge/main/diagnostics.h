#pragma once
#include "esp_err.h"
#include "cJSON.h"
void diagnostics_event(const char *category, const char *message, int error);
cJSON *diagnostics_snapshot(void);
esp_err_t diagnostics_check(void);
