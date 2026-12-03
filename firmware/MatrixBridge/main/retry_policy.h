#pragma once
#include <stdbool.h>

/* Do not reset on TCP connect: only a stable authenticated session recovers. */
static inline unsigned bridge_retry_seconds(unsigned failures)
{
    if (failures >= 8) return 900;
    return 5U << (failures ? failures - 1 : 0);
}
