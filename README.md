# XmlText field type for eZ Platform

[![Build Status](https://img.shields.io/travis/ezsystems/ezplatform-xmltext-fieldtype.svg?style=flat-square&branch=master)](https://travis-ci.org/ezsystems/ezplatform-xmltext-fieldtype)
[![Downloads](https://img.shields.io/packagist/dt/ezsystems/ezplatform-xmltext-fieldtype.svg?style=flat-square)](https://packagist.org/packages/ezsystems/ezplatform-xmltext-fieldtype)
[![Latest release](https://img.shields.io/github/release/ezsystems/ezplatform-xmltext-fieldtype.svg?style=flat-square)](https://github.com/ezsystems/ezplatform-xmltext-fieldtype/releases)
[![License](https://img.shields.io/github/license/ezsystems/ezplatform-xmltext-fieldtype.svg?style=flat-square)](LICENSE)

This is the XmlText field type for eZ Platform. It was extracted from the eZ Publish / Platform 5.x as it has been suceeded by docbook based [RichText](https://github.com/ezsystems/ezplatform-richtext) field type.


### Support limitations

- 2.x: For eZ Platform v3, this bundle is **only** supported for the purpose of migrating content from XmlText to RichText field type
- 1.x: For eZ Platform v1 & v2, this bundle is supported for two use cases: Migration to Richtext, & rendering via Platform frontend\*.

_* While it does support editing via Platform Admin UI it is only editable as raw xmltext in a textbox, so supported use as of this field type is for temprary upgrde scenarios where legacy admin interface is used, and frontend code is being developed/migrated to eZ Platform stack (including to Symfony)._


## Installation

NOTE: This package comes already bundled with [Legacy Bridge](https://github.com/ezsystems/LegacyBridge). However if you would rather like to 1. migrate your content directly to eZ Platform to take full advantage of it, or 2. otherwise don't want to use legacy but need this field type for some legacy content usage within pure eZ Platform setup, then run the following:

```
composer require --update-with-all-dependencies "ezsystems/ezplatform-xmltext-fieldtype"
```

And lastly enable the bundle by adding `new EzSystems\EzPlatformXmlTextFieldTypeBundle\EzSystemsEzPlatformXmlTextFieldTypeBundle(),` to `app/AppKernel.php` list of bundles.

----

_Once you have migrated your content you can remove the bundle from both `app/AppKernel.php` and `composer.json`. Do so
only when no field is left in the old format, see [Fields that were not converted](#fields-that-were-not-converted)._


## Migrating from XmlText to RichText

**Warning: As of 1.6 this is now fully supported, but regardless of that always make a backup before using the migration tools.**

This package provides tools to migration existing XmlText fields to RichText, the enriched text format eZ Platform uses.
The tool comes as a Symfony command, `ezxmltext:convert-to-richtext`.

It will do two things:

- convert `ezxmltext` field definitions to `ezrichtext` field definitions
- convert `ezxmltext` fields (content) to `ezrichtext`

We recommend that you do a test run first using something like:

```
php bin/console ezxmltext:convert-to-richtext -v --concurrency=2 --dry-run
```

The `-v` flag will output logs to the console, making it easy to track the conversion work that is being done.
This is an example of a successful conversion log entry for one field:

```
[2016-02-03 15:25:52] app.INFO: Converted ezxmltext field #745 to richtext {"original":"<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<section xmlns:image=\"http://ez.no/namespaces/ezpublish3/image/\" xmlns:xhtml=\"http://ez.no/namespaces/ezpublish3/xhtml/\" xmlns:custom=\"http://ez.no/namespaces/ezpublish3/custom/\"/>\n","converted":"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<section xmlns=\"http://docbook.org/ns/docbook\" xmlns:xlink=\"http://www.w3.org/1999/xlink\" xmlns:ezxhtml=\"http://ez.no/xmlns/ezpublish/docbook/xhtml\" xmlns:ezcustom=\"http://ez.no/xmlns/ezpublish/docbook/custom\" version=\"5.0-variant ezpublish-1.0\"/>\n"}
```

It contains, in a JSON structure, the `original` (ezxmltext) value, and the `converted` (ezrichtext) value that has been
written to the database.

Once you are ready to convert, drop `-v` and `--dry-run`.

### Fields that were not converted

The command does not change a field when it cannot read the stored XML or when the conversion has no complete result. At
the end it lists these fields with the reason, and its exit code is 1:

```
1 field(s) could not be converted and are unchanged:
- Field "body" (#745) of content item #52, version 3, language eng-GB: Unable to parse ezxmltext. Invalid XML format
```

The content type is converted at that point, while these fields still have the old format. Until they are converted, the
page and the editor show them empty or without formatting. Therefore:

- Do not edit these fields in the editor: publishing would store what the editor shows.
- Do not remove this package: without it, the content items with such a field cannot be loaded at all.

Correct the XML of each field in the database, in the column `data_text` of the table `ibexa_content_field`, in the row
with this id and version. With `--export-dir` the command also writes the stored text of each of these fields to a file.
These files hold content: use a private directory, not one that a web server delivers.
Then run the command again. It converts only the fields that are left. You can also stop the command at any time and run
it again: each field is either converted or unchanged.

This shows how many fields are left, without converting anything:

```
php bin/console ezxmltext:convert-to-richtext --count
```

Older versions and drafts count too. Remove the package only when the number is 0.

Earlier versions of the command did not leave such fields unchanged. If the log of your conversion contains the message
"Unable to parse ezxmltext. Invalid XML format" (level "info"), then the field named in the next line, "Converted
ezxmltext field #…", was not converted from its own content but got the text of the field converted before it. The
conversion overwrote its old content, so only a backup from before the conversion can bring it back. This can only be seen
if messages of level "info" were kept, and if several sub-processes wrote into one log, the next line can belong to
another process.

### Fields to correct after the conversion

Some content is allowed in XmlText but not in RichText, for example a whole paragraph inside of an inline custom tag.
The command keeps such content and stores it, but the result does not fit the RichText schema. It then logs what does not
fit, followed by the place of the field:

```
Field "body" (#745) of content item #52, version 3, language eng-GB was converted with errors, see above. Its content is kept. Open the content item, correct this field and publish it.
```

Open each of these content items, correct the field and publish it.

Up to v5.0.4 the command dropped text in two cases: text inside of elements, after comments and in further CDATA sections
of a `literal` with `class="html"`, and the content of an inline custom tag that has no text of its own, for example when
all of it is bold. Only content that was converted with such a version is affected. To convert it again you need the
original XML, so keep a backup of the database from before the conversion.

### Correct custom tags of an earlier conversion

Earlier versions could turn a custom tag with paragraphs into an inline tag. The online editor cannot edit such a tag
correctly. List these tags first:

```
php bin/console ezxmltext:convert-to-richtext --check
```

Then define the custom tags of your texts in the configuration of rich text, because the definition decides what a tag
becomes. Make a backup of the database first. Look at the changes before they are made, and correct the fields:

```
php bin/console ezxmltext:convert-to-richtext --correct-inline-tags --dry-run
php bin/console ezxmltext:convert-to-richtext --correct-inline-tags
```

All versions of the content are corrected. A field is only written when its text, its values, its links and its
embedded content stay the same and the result is valid rich text. Every tag that cannot be corrected is listed with the
reason, and the command then ends with exit code 1. Nobody should edit content while the command runs. Clear the cache
afterwards.

The command cannot bring back text that is missing in the database.

## Copyright

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.

The copyright notices of the original authors stay valid.
