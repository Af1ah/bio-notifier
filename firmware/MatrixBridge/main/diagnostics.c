#include "diagnostics.h"
#include "relay.h"
#include "esp_system.h"
#include "esp_timer.h"
#include "esp_http_client.h"
#include "esp_crt_bundle.h"
#include "freertos/FreeRTOS.h"
#include "freertos/task.h"
#include <strings.h>
#include <stdio.h>
#include <string.h>

#define EVENTS 24
static portMUX_TYPE mux = portMUX_INITIALIZER_UNLOCKED;
static struct { unsigned seq, second; char category[24], message[112]; int error; } events[EVENTS];
static unsigned sequence;
static bool probing;
static int64_t last_check;
static struct { bool complete, tcp, matrix, redirect,https; unsigned elapsed_ms, second; int http, error; char target[16]; } probe;

void diagnostics_event(const char *category, const char *message, int error)
{
    portENTER_CRITICAL(&mux);
    unsigned seq=++sequence, i=(seq-1)%EVENTS;
    events[i].seq=seq;events[i].second=esp_timer_get_time()/1000000;
    snprintf(events[i].category,sizeof(events[i].category),"%s",category);
    snprintf(events[i].message,sizeof(events[i].message),"%s",message);events[i].error=error;
    portEXIT_CRITICAL(&mux);
}
static esp_err_t http_event(esp_http_client_event_t *event)
{
    if(event->event_id==HTTP_EVENT_ON_HEADER && event->header_key && event->header_value && !strcasecmp(event->header_key,"Location")) {
        bool absolute=!strncasecmp(event->header_value,"http://",7)||!strncasecmp(event->header_value,"https://",8)||!strncmp(event->header_value,"//",2);
        portENTER_CRITICAL(&mux);probe.redirect=absolute;portEXIT_CRITICAL(&mux);
    }
    return ESP_OK;
}
static void check_task(void *unused)
{
    (void)unused;int64_t start=esp_timer_get_time();esp_ip4_addr_t target;bool ready;unsigned clients;
    relay_status(&target,&ready,&clients);uint16_t port;bool matrix_ui;relay_details(&port,&matrix_ui);
    char address[16],url[64];snprintf(address,sizeof(address),IPSTR,IP2STR(&target));
    portENTER_CRITICAL(&mux);memset(&probe,0,sizeof(probe));snprintf(probe.target,sizeof(probe.target),"%s",address);portEXIT_CRITICAL(&mux);
    esp_err_t error=relay_check(target,port);bool tcp=error==ESP_OK;int status=0;bool matrix=false,escaped=false;
    if(tcp){
        snprintf(url,sizeof(url),"%s://%s%s",port==443?"https":"http",address,matrix_ui?"/home.html":"/doc/index.html");
        esp_http_client_config_t config={.url=url,.crt_bundle_attach=esp_crt_bundle_attach,.timeout_ms=3000,.disable_auto_redirect=true,.event_handler=http_event,.buffer_size=1024};
        esp_http_client_handle_t http=esp_http_client_init(&config);
        if(http){
            esp_http_client_set_header(http,"Connection","close");
            error=esp_http_client_open(http,0);
            if(error==ESP_OK){
                if(esp_http_client_fetch_headers(http)<0)error=ESP_FAIL;
                else{
                    status=esp_http_client_get_status_code(http);
                    char body[4097];int n=esp_http_client_read_response(http,body,sizeof(body)-1);
                    if(n<0)error=ESP_FAIL;
                    else{body[n]=0;matrix=strstr(body,"Matrix")||strstr(body,"MATRIX")||strstr(body,"COSEC");escaped=strstr(body,"window.top.location")&&strstr(body,"http://");}
                }
            }
            esp_http_client_cleanup(http);
        }else error=ESP_ERR_NO_MEM;
    }
    portENTER_CRITICAL(&mux);probe.complete=true;probe.https=port==443;probe.tcp=tcp;probe.matrix=matrix;probe.redirect|=escaped;probe.http=status;probe.error=error;probe.elapsed_ms=(esp_timer_get_time()-start)/1000;probe.second=esp_timer_get_time()/1000000;probing=false;portEXIT_CRITICAL(&mux);
    diagnostics_event("device_check",error==ESP_OK?"Device web check completed":"Device check failed; review TCP, TLS trust and HTTP results",error);
    vTaskDelete(NULL);
}
esp_err_t diagnostics_check(void)
{
    int64_t now=esp_timer_get_time();
    portENTER_CRITICAL(&mux);bool busy=probing || (last_check && now-last_check<5000000);if(!busy){probing=true;last_check=now;}portEXIT_CRITICAL(&mux);
    if(busy)return ESP_ERR_INVALID_STATE;
    if(xTaskCreate(check_task,"matrix_check",10240,NULL,3,NULL)!=pdPASS){portENTER_CRITICAL(&mux);probing=false;portEXIT_CRITICAL(&mux);return ESP_ERR_NO_MEM;}
    return ESP_OK;
}
cJSON *diagnostics_snapshot(void)
{
    // Copy bounded state before allocating JSON; never allocate while interrupts are disabled.
    typeof(events) copy;typeof(probe) result;unsigned seq;bool busy;
    portENTER_CRITICAL(&mux);memcpy(copy,events,sizeof(copy));result=probe;seq=sequence;busy=probing;portEXIT_CRITICAL(&mux);
    cJSON *root=cJSON_CreateObject();if(!root)return NULL;
    cJSON *log=cJSON_AddArrayToObject(root,"events"),*check=cJSON_AddObjectToObject(root,"check");
    if(!root||!log||!check){cJSON_Delete(root);return NULL;}
    cJSON_AddNumberToObject(root,"reset_reason",esp_reset_reason());
    cJSON_AddStringToObject(root,"log_scope","Current boot; no passwords, cookies or request bodies recorded");
    unsigned first=seq>EVENTS?seq-EVENTS+1:1;
    for(unsigned n=first;n<=seq;n++){unsigned i=(n-1)%EVENTS;cJSON *entry=cJSON_CreateObject();if(!entry)continue;cJSON_AddNumberToObject(entry,"seq",copy[i].seq);cJSON_AddNumberToObject(entry,"uptime_s",copy[i].second);cJSON_AddStringToObject(entry,"category",copy[i].category);cJSON_AddStringToObject(entry,"message",copy[i].message);cJSON_AddNumberToObject(entry,"error",copy[i].error);cJSON_AddItemToArray(log,entry);}
    cJSON_AddBoolToObject(check,"running",busy);cJSON_AddBoolToObject(check,"complete",result.complete);cJSON_AddStringToObject(check,"target",result.target);cJSON_AddBoolToObject(check,"tcp",result.tcp);cJSON_AddBoolToObject(check,"https",result.https);cJSON_AddBoolToObject(check,"matrix",result.matrix);cJSON_AddBoolToObject(check,"absolute_redirect",result.redirect);cJSON_AddNumberToObject(check,"http_status",result.http);cJSON_AddNumberToObject(check,"error",result.error);cJSON_AddNumberToObject(check,"elapsed_ms",result.elapsed_ms);cJSON_AddNumberToObject(check,"uptime_s",result.second);
    return root;
}
