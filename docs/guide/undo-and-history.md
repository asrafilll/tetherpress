# Undo and history

CordWP saves every change an AI app makes, together with what it looked like before. You can see each change and undo it.

## See what changed

- **CordWP → Home** shows the latest changes and anything that needs your attention.
- **CordWP → Activity** lists every AI action on the site, newest first. Each line shows what was done, which app did it, and when.

Open a change to see its details:

- the before and after, with removed words in red and added words in green
- who asked for it, and in which app
- what the AI app said about the change
- what CordWP saved before the change

## Undo a change

1. Open the change in **CordWP → Activity** (or press **Undo** next to it on the Home screen).
2. Press **Undo this change** and confirm.

The item goes back to how it was before the AI app changed it. A change can touch several things at once, for example the alt text of 23 images. Undo puts all of them back together.

If you undo something by mistake, open the same change again and redo it.

### When someone edited it afterwards

If a person or another app changed the same item after the AI app did, CordWP tells you before it undoes anything. Undoing the AI change would also remove that later edit, so check the item first. The Home screen shows these cases under **Needs you**.

### Posts the AI app created

Undoing a created post or page moves it to the trash. Nothing is deleted for good, so you can still restore it from **Posts → Trash**.

The same goes for images an AI app uploaded, menu links it added and comment replies it wrote: undo moves them to the trash. When an AI app deletes a post, an image or a menu link, it goes to the trash too, and undo brings it back. A deleted category or tag comes back with the same posts.

### What undo will not do

Undo never does something you could not do yourself. If a change took a published post offline and you cannot publish posts, undo will not publish it again; it tells you to ask an editor, or you can undo only the other fields (for example the title). An administrator can undo the whole change.

## Ask the AI app to undo

You can also undo in the chat:

> Undo the last change you made on my site.

> Show me the changes you made today, then undo the one on the About page.

The AI app can list recent changes and undo them by their change number. Each change it makes comes back with that number.

## Preview before changing

Every change can be tried first without saving it. Ask the AI app:

> Show me what you would change on the About page, but do not save it yet.

It gets the before and after back and can show them to you. Nothing is saved until you tell it to go ahead.

## What cannot be undone

Some actions have nothing to put back, for example clearing a cache or sending an email through another plugin. Activity marks these **No undo**. A failed action is marked **Failed**; nothing changed, and the details say why.

## How long history is kept

The options for the change history are under **CordWP → Settings → History**. Changes older than the length you pick there are removed once a day, and can no longer be undone.

If you delete CordWP from the Plugins screen, the history, activity log and settings stay in the database, so reinstalling picks up where you left off. Connections always end. To remove everything with the plugin, turn on **Settings → Advanced → Remove all CordWP data when I delete the plugin** first. Your posts and pages stay as they are either way.

## Weekly summary email

Turn on **Settings → History → Email me a weekly summary** to get a short email every Monday morning. Every administrator of the site gets it. It lists the changes each AI app made in the past 7 days, calls that failed, and anything that needs you, with a link to the CordWP Home screen. In a week without AI activity, no email is sent.
