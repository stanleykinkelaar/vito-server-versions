# Security

The plugin runs inside Vito, which holds SSH access to your servers, and it runs commands on them, including installing PHP updates. Please report a weakness privately.

## Reporting a vulnerability

Use [Report a vulnerability](https://github.com/stanleykinkelaar/vito-server-versions/security/advisories/new) on GitHub. Please do not open a public issue.

Include what you found, how to reproduce it, and which plugin and Vito versions you used. You will get an answer within a week. Once a fix is released, the advisory is published with credit to you, unless you prefer otherwise.

## What counts

* Any command the plugin runs on a server, and input that can change what it runs.
* The PHP update actions and the release watch: updating the wrong server, the wrong packages, or at the wrong time.
* Anything that lets a Vito user see or change servers, projects or data they have no access to in Vito itself.

## Supported versions

Only the latest release gets fixes, on the Vito versions the tests run against: the current release, the newest beta and the 4.x branch.
