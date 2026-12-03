#pragma once
#include <stdbool.h>

/* Scan the router first; retain the two Matrix factory subnets without duplicates. */
static inline unsigned bridge_scan_subnets(bool private_router, unsigned router, unsigned out[3])
{
    unsigned count = 0;
    if (private_router) out[count++] = router;
    if (!private_router || router != 10) out[count++] = 10;
    if (!private_router || router != 50) out[count++] = 50;
    return count;
}
