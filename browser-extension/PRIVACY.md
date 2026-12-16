# Privacy policy for Pandatask Quick Capture

Pandatask Quick Capture saves tasks and notes to the WordPress site you connect in its settings. This policy describes what the add-on stores on your device, what it sends to that site, and what it never does.

## What is stored on this device

- Your connection settings, including the site URL, your username and your Application Password, in the add-on's local storage. The password is never shown back to you in the settings page. Leaving the password field blank keeps the saved password, and typing a new one replaces it.
- A short-lived task draft and any staged right-click capture, each kept until 24 hours after its last edit.
- Unfinished note drafts, including selected text and any images you added, in this browser profile's IndexedDB, separated by site and account. You can resume or discard them from the popup's unfinished notes list.
- No credentials or drafts are kept in sync storage, and nothing is sent anywhere except the site you connected.

## What is sent to your site

When you save a task or note, the add-on sends to your configured site only:

- Your username and Application Password, as HTTP Basic authentication over HTTPS (HTTP is allowed only for localhost development). Use a dedicated, revocable Application Password, never your normal login password.
- The task or note text you wrote, and the page link, selected text, clicked link or image, and images you chose to include.
- Requests to list your writable boards, projects and other choices needed to complete the capture form.

There is no telemetry, analytics, advertising or tracking. The add-on does not use browser cookies for these requests, does not capture in the background, and does not send data to the add-on publisher or any other third party.

## Permissions and why each one is needed

| Permission | Why it is needed |
| --- | --- |
| `activeTab` | When you open the popup or use the menu, read the current page title, URL and selection so they can become the capture's source. |
| `scripting` | Read the selected text from the active tab after you open the popup. Your selection is never read in the background. |
| `storage` | Keep your connection settings, short-lived task drafts and staged captures in local storage on this device. |
| `contextMenus` | Provide the right-click actions to create a task or keep a note on pages, selected text, links and images. |
| `optional_host_permissions` | Request access to your Pandatask site only when you save a connection in settings. The grant covers that site's protocol and hostname, so the add-on also asks you to use the canonical site URL. The add-on sends API requests only to the configured site. |

For Firefox, the manifest also declares the data types sent to your site: authentication information, browsing activity in the form of the page URL you capture, and website content in the form of the page title and selected text you choose to include.

## Retention and deletion

- Task drafts and staged right-click captures expire after 24 hours without edits. Expired records are not restored; they are cleared when a new right-click capture is opened, when an expired capture is reopened, or when you next connect.
- Unfinished note drafts are flagged in the popup after 30 days, listed with their age, and given a Delete action. Nothing in IndexedDB is deleted silently because of its age. Older drafts can still be resumed and saved, or deleted by you.
- Choosing **Forget connection** in settings removes your saved credentials and task drafts, keeps unfinished notes unless you select the option to discard them for that account, and revokes the add-on's host access for that site where your browser allows it. If revocation fails, remove the site access in your browser's add-on settings.
- Copies already saved to your WordPress site are governed by that site's own retention and privacy policy, not by this add-on. Revoke the Application Password in your WordPress profile if you no longer need it.

Browser storage can still be lost through profile deletion, extension removal or browser cleanup. Local drafts are not a backup of notes already saved to your site.
