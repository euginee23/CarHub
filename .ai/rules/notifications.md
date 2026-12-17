---
paths:
  - 'resources/views/components/notifications/**'
---

# Notifications

## One notification row for the bell and the Notifications page
Both the bell dropdown and pages::notifications.index (route notifications.index, linked as "See all notifications" and in the account menu) render <x-notifications.item>, which calls the host component's open() action. Change the row there, not in either page, and give every new notification type an entry in NotificationPresenter::present() so both show the right icon, chip and destination.
