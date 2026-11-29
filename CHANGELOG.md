# Changelog

All notable changes to SEOCart Gateway for Authorize.Net are documented in this file.

The format is based on [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/), and
the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Before
version 1.0, a **minor** version may contain breaking changes and a **patch** version does
not.

## [Unreleased]

- The checkout's card form: when the shopper places the order, Authorize.Net's own payment form opens
  over the page, the card is typed into it, and its one-time token pays for the order. Each press of
  Place opens the form again, a retry included, and the form's look and accessibility are
  Authorize.Net's. Authorize.Net's form page loads Google Tag Manager and Google Analytics scripts and
  sets Cloudflare cookies on its own domain; the extension requests nothing from Google.
- Take card payments through Authorize.Net, with the card typed only into Authorize.Net's own
  script: authorize at checkout, then capture in full or in part, or void; refund in full, or in part
  once Authorize.Net has settled the payment; and follow, through Authorize.Net's webhook, its
  authorizations and its fraud filters' decisions on payments held for review. For Authorize.Net
  accounts in the United States, in US dollars.

## [0.1.0]

- The extension's starting point, generated from SEOCart's extension template. It does not do
  anything yet.
