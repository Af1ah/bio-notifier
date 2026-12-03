#include <assert.h>
#include <stdio.h>
#include "scan_policy.h"
#include "retry_policy.h"
int main(void)
{
    unsigned plan[3];
    for (unsigned subnet=0;subnet<256;subnet++) {
        unsigned count=bridge_scan_subnets(true,subnet,plan);
        assert(count==(subnet==10 || subnet==50 ? 2 : 3));
        assert(plan[0]==subnet);
        unsigned matches=0;
        for(unsigned i=0;i<count;i++) {
            if(plan[i]==subnet)matches++;
            for(unsigned j=i+1;j<count;j++)assert(plan[i]!=plan[j]);
        }
        assert(matches==1);
    }
    assert(bridge_scan_subnets(false,0,plan)==2 && plan[0]==10 && plan[1]==50);
    unsigned previous=0;
    for(unsigned failures=1;failures<=1000;failures++) {
        unsigned delay=bridge_retry_seconds(failures);
        assert(delay>=previous && delay<=900);
        if(failures>=8)assert(delay==900);
        previous=delay;
    }
    puts("PASS: all router subnets, no duplicate scans, and sustained-failure cooldown");
}
