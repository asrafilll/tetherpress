# Turning things off

Everything is on by default, so AI apps can help with anything on your site. You can switch things off at any time. Nothing you switch off is lost; switch it on again and it works as before.

## Pause all AI access

Go to **TetherPress → Settings → General** and turn off **AI access**. Every AI app stops at once, whichever way it is connected. The badge at the top of the TetherPress screens changes from **AI access on** to off.

Your connections stay saved. When you turn AI access back on, the apps work again without signing in again.

While AI access is paused, an AI app that tries to do something gets a clear message that an administrator paused AI access.

## Turn off single abilities

**TetherPress → Abilities** lists everything an AI app can do on your site, grouped by area (posts, media, menus…) and by plugin. Each group starts closed and shows how many of its abilities are on. Click a group's name to open it. Each ability is labelled **Reads**, **Changes** or **Deletes**.

- Turn off one ability with its switch, for example "Refund an order".
- Turn off a whole group with the switch next to its name.
- **Turn all off** switches off every ability at once, so you can then turn on only the ones you want.

The search box and the on/off filter look in every group and open the groups that match. **Open all groups** shows the whole list.

## Disconnect an app

**TetherPress → Connected apps** shows every AI app that can reach your site, who connected it, and when it was last used. Press **Disconnect** to remove one. To use it again, connect it again from **TetherPress → Connect an AI**.

For apps connected with an application password, you can also go to **Users → Profile → Application Passwords** and press **Revoke**.

## Choose who can connect AI apps

**TetherPress → Settings → General → Who can connect AI apps** sets which user roles may connect an app. An app always works with the rights of the person who connected it.

## Plugin support

TetherPress includes plugin packs for popular plugins such as page builders, SEO and translation plugins. A pack turns on only when its plugin is active. You can switch packs off under **TetherPress → Settings → Plugin support**.

With WP-CLI, list the pack ids to turn off (see [Plugin packs](packs.md) for the ids):

```sh
wp option update tetherpress_packs_disabled '["woocommerce"]' --format=json
```

## For developers: WP-CLI

The same switches are stored as options, so you can set them with WP-CLI:

```sh
wp option update tetherpress_enabled 0          # pause all AI access (1 = on)
wp option update tetherpress_disabled_abilities '["some/ability"]' --format=json
```
