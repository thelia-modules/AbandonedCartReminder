# Abandoned Carts Reminder

Detects carts left behind, mails up to three reminders carrying a signed link back to the cart,
and reports what those reminders brought back.

Requires **Thelia 3.3** or later. The 2.x line lives on the `thelia2` branch and is not maintained
here.

## Install

```bash
composer require thelia/abandoned-cart-reminder-module
```

Then activate the module in the back office, or:

```bash
bin/console module:activate AbandonedCartReminder
```

Activation creates its two tables and seeds the three e-mail templates and the default settings.
Re-activating never overwrites templates a merchant has edited.

## Set the shop URL first

The reminders are sent from the command line, where the only source of an absolute URL is the
shop's own setting. **Without it every recovery link points at `http://localhost` and no customer
can follow one.** Set `url_site` in *Configuration > Configuration parameters*.

The command refuses to send while it is empty, and says so.

## Schedule the command

Pick one way to run the command. They are exclusive: use either the crontab or the shop's
scheduler, not both.

**Crontab.** Add a line to the server's crontab:

```bash
0 * * * * /path/to/php /path/to/thelia/bin/console remind:abandoned-carts >> /path/to/thelia/var/log/abandoned-carts.log 2>&1
```

**Scheduler.** The command registers itself as an hourly task of the shop's scheduler. Nothing to
add to a crontab; the scheduler worker must be running (Thelia 3.3.0 or later):

```bash
bin/console messenger:consume scheduler_thelia
```

On several servers, the scheduler only runs the task once per tick if its lock and state are shared:
set a `LOCK_DSN` that all of them reach (Redis, a database, ...; not the default `flock`) and a
shared `THELIA_CACHE_DSN`. Without them each server runs the task on its own and every one of them
sends.

When the lock lives in a shared store, it expires after its TTL: a run that outlasts the TTL
loses the lock and another server may start. Keep the TTL longer than the longest run.

If both are in place on the same server, the second execution skips its turn: the command takes a
lock, and a run that finds it held exits without sending anything. That lock is local to the
machine: the command does not use `LOCK_DSN`. On several servers it does not stop a crontab on one
from overlapping the scheduler on another, so keep to one of the two and remove the other.

The scheduler runs it every hour by default. To change the frequency, set `ABANDONED_CART_REMINDER_FREQUENCY`
to a duration the scheduler understands (for example `30 minutes`); left empty, it falls back to every hour.
To stop the scheduler from running it, do not run the worker.

Hourly is enough: the delays are configured in hours, and nothing is lost by checking less often
than the shortest one. The command is safe to run concurrently with a shop under load — it never
runs inside a visitor's request and sends in batches.

| Option | |
|---|---|
| `--dry-run` | Reports what would be sent, without sending or recording anything |
| `--limit N` | Caps how many reminders this run may send. Counts reminders sent, not carts examined |

## Configure

*Modules > Abandoned Carts Reminder* carries the settings, what the reminders brought back, and
the list of followed carts with a search and sortable columns.

| Setting | Default | |
|---|---|---|
| First reminder delay | 4 h | Hours of inactivity before a cart is reminded |
| Second reminder delay | 24 h | Hours after the first reminder |
| Third reminder delay | 72 h | Hours after the second reminder |
| Recovery link lifetime | 7 days | Minimum 60 seconds |
| Reminders per run | 200 | Caps one command run |
| Ask visitors for their email | on | Shows a form on the cart page to visitors without an account. Turned off, only customers with an account are reminded |

A delay **left empty** disables that reminder and stops the chain there, so a shop that wants a
single reminder empties the second one. A delay of **zero** means due at once — the two are not the
same thing.

Keep the chain shorter than `purification_cart_no_order_days` (60 days by default), or the
maintenance purge deletes carts before their last reminder. The command warns when it does not.

## Who gets reminded

A cart is reminded when it holds at least one item, has not changed since the first delay, has no
order, and carries a usable address — either the account it belongs to, or an address the visitor
left on the cart page.

An order the customer places with another cart, from another device for instance, ends the reminders
of every cart they had not touched since. A cart filled after that order is reminded as usual.

A customer stops it in one click from any reminder. The refusal holds for their future carts too,
and anonymizing an account erases it along with the rest of that address's history.

## What a reminder shows

The lines carry the price the customer pays, promotion included, taxed for the delivery address of
the cart, else for the default address of the customer. With one domain per language, the links lead
to the domain of the language of the customer (Thelia 3.3.5, 3.4.1 or later; before, to the default
domain). A theme that overrides the templates should print `REAL_TOTAL_TAXED_PRICE`.

## The recovery link

The link is signed with a key derived from the application secret, carries its own expiry, and is
accepted once. The signature covers the customer's current password hash, so changing a password
retires every link issued before it. Following a link opens a **restricted session**: it cannot
change a password or delete the account, and it is never opened for a cart with no account behind
it: a guest gets the cart back without being signed in.

The customer gets the abandoned cart itself back, not a new one, **at the prices of the day**: the
lines, the discount and the postage are priced again when the link is followed. The stock is checked
by the shop on the cart page and at the order, as for any cart. When the shop replaced the cart by a
copy in the meantime (a visit without signing in, from the same browser), the link follows the copy.

Every refusal answers the same way — expired, tampered with, already used, unknown or rate limited
all land on the shop front — so the answer never says which links name something real. The route is
capped per cart and per client.

## What the recovered figure covers

A cart deleted by the maintenance purge leaves the list with its history, so the total covers the
retention window of carts without an order rather than all time. The screen says so.
