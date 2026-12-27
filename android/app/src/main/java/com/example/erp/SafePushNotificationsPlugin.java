package com.example.erp;

import android.Manifest;
import com.capacitorjs.plugins.pushnotifications.PushNotificationsPlugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;

@CapacitorPlugin(
    name = "PushNotifications",
    permissions = @Permission(strings = { Manifest.permission.POST_NOTIFICATIONS }, alias = "receive")
)
public class SafePushNotificationsPlugin extends PushNotificationsPlugin {

    @Override
    @PluginMethod
    public void register(PluginCall call) {
        try {
            super.register(call);
        } catch (Exception ex) {
            call.reject("Push notifications are not configured on this device (Firebase not initialized).", ex);
        }
    }

    @Override
    @PluginMethod
    public void unregister(PluginCall call) {
        try {
            super.unregister(call);
        } catch (Exception ex) {
            call.reject("Push notifications are not configured on this device (Firebase not initialized).", ex);
        }
    }
}
