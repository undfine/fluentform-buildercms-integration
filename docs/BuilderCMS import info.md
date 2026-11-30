# BuilderCMS Prospect Import Technical Specifications

How to import prospect data from external websites into the BuilderCMS (CMS) database. This consolidates two BuilderCMS documents: the original 2022 "Importing Prospect Data from External Websites into CMS" (GET query string and JSON) and the updated "CMS Prospect Import Spec" (JSON/POST only, dated 7/24/2020 in its footer), plus behaviour observed while building this plugin (last section). Where the plugin differs from the documents, it says so.

CMS Technical Support: 561-214-4780 · support@buildercms.com

## 1. Implementation Workflow

1. Review the documentation.
2. Call CMS Technical Support to get a test login to the CMS system.
3. Implement with the test Community ID, submit a test and verify. The 2022 spec names **215**; the updated spec names **1213**. Both have been confirmed working with the legacy GET method.
4. When a test succeeds, contact CMS Technical Support to validate it.
5. Receive the production Community ID and go live, with final testing with support.

**Spam rule:** a submission whose First and Last name match is rejected as spam. Never test with matching names.

## 2. Submission Methods

### Method A: Query String (GET) — "legacy"

No username or password; the Community ID identifies the property.

* **Base URL**: `https://www.buildercms.com/cms/custom/ProspectImport.aspx`
* **Parameter**: `ProspectData` — `...ProspectImport.aspx?ProspectData=datastring`
* **Format**: `Label:Value` pairs separated by tildes (`~`), e.g. `FirstName:Bob~LastName:Scott~Email:oldfolks@bloomington.com`
* **Encoding**: URL-encode the data string only (PHP `urlencode()`; ASP.NET `Server.UrlEncode()`). The `?` and `=` of the query string are not encoded.
* **Field names** are not case-sensitive. Names that aren't part of the spec are stored in the CMS Notes collection.
* **Custom fields**: the 2022 spec describes Custom1–Custom4 as user-definable fields for data that has no CMS field (handled case by case). The updated spec lists Custom1–Custom26. The plugin sends Custom7+ and `utm_*` in legacy mode too; the import is accepted, but whether BuilderCMS stores them hasn't been confirmed (the admin summary email doesn't list them).
* **Example data**:

```
FirstName:John~LastName:Smith~CommunityNumber:215~FollowupCode:E~Source:Newspaper~Email:jsmith@buildercms.com~Phone:5551112222~StreetAddress:315 W. Gordon Pike Ave~City:Bloomington~State:IN~Zip:47403~Comments:Please send a brochure. Thank you~Custom1:CustomData1~AdminEmail:youradmin@domain.com
```

* **Submitting**: do it from the server and read the returned HTML. (A 1-pixel image whose `src` is the URL works but hides success or failure.)
* **Success check**: the response contains the string `ImportSuccessful`.

### Method B: JSON Web Service (POST) — "modern"

* **Endpoint**: `POST https://buildercms.com/cms/CmsService.svc/CMSProspectImport`
* **Body**: RAW, type **Plain Text** (send `Content-Type: text/plain`). The service rejects `application/json` with "unrecognized http body format value 'Json'. The expected body format value is 'Raw'."
* **Shape**: the prospect object **wrapped in a JSON array**, with `Username` and `Password` in the body:

```json
[{
  "Username": "SampleUserName",
  "Password": "SamplePassword",
  "CommunityNumber": "1213",
  "FirstName": "John",
  "LastName": "Smith",
  "FollowupCode": "E",
  "Source": "Newspaper",
  "Email": "jsmith@buildercms.com",
  "Phone": "5551112222",
  "StreetAddress": "315 W. Gordon Pike Ave",
  "City": "Bloomington",
  "State": "Indiana",
  "Zip": "47403"
}]
```

* **Username and Password** are provided by CMS; call support to get them.
* **Mandatory for JSON**: CommunityNumber, UserName, Password, FirstName, LastName, FollowupCode, Source, Email (the updated spec marks Email mandatory here, though it is optional in the field table below).
* **Documented response**: `"Successfully Imported"` on success, or `"Error Message – Details"` on failure. **Observed** replies differ; see section 6.
* The updated spec's VB.NET sample sends `Content-Type: application/x-www-form-urlencoded`. The plugin sends `text/plain`, which is what works.

### Broker import (documented, not used by the plugin)

* **Endpoint**: `POST https://buildercms.com/cms/CmsService.svc/CMSBrokerImport`, same body rules as the prospect import.
* **Mandatory**: CommunityNumber, UserName, Password, ServiceCompanyName, EmailAddress, FirstName, LastName, StreetAddress, Zip.
* **Optional**: WorkPhone, MobilePhone, Fax, AgentLicense, BrokerCustom1–BrokerCustom4, Notes.
* This creates a broker record. The plugin instead marks a prospect as a broker with `PurchaseType = Broker`.

## 3. Data Integrity & Validation Rules

* **Spam filter**: matching First and Last name is rejected.
* **Validate before sending**: check email addresses, phone numbers and zip codes on the form. Bad data that CMS rejects must be entered manually, and correcting it later means contacting the person again.
* **Double submissions**: disable the submit button after the first click, or redirect to a result page, so double clicks don't create duplicates.
* **Blank values**: only send name/value pairs the registrant filled in. Do not send blank values.
* **Backup**: capture records as CSV or in a database. At minimum, archive the fully encoded submission string and a timestamp, so data can be recovered after an outage.
* **Failure notice**: if CMS doesn't respond or returns an error, email support@buildercms.com with the submitted string, any response details, and any other input details available.

## 4. Field Specification

Field names are not case-sensitive. "Notes" are from the updated spec unless stated.

| Required | Field | Data | Example / allowed values | Notes |
| --- | --- | --- | --- | --- |
| yes | FirstName | string(30) | John | First and Last name cannot match |
| yes | LastName | string(50) | Smith | First and Last name cannot match |
| yes | CommunityNumber | constant | 1213 | Provided by CMS (test: 215 or 1213) |
| yes | FollowupCode | constant | A, B, C, D, E, F | Typically E; the customer may specify otherwise |
| yes | Source | string(50) | Newspaper | |
| no | SourceDetail | string(50) | New York Times | |
| no | AutoFollowupPlan | constant | Home Magazine | Customer defines values |
| no | Email | string(100) | jsmith@buildercms.com | |
| no | EmailOptOut | constant | True / False | True checks the Email Opt Out box |
| no | Phone | string(20) | 555-315-2120 | |
| no | WorkPhone | string(20) | 555-785-6351 | |
| no | CellPhone | string(20) | 555-584-7610 | |
| no | BestContact | constant | Home, Work, Email, Mobile, Text, Broker, WhatsApp, WeChat, Other | Must match one |
| no | StreetAddress | string(500) | 315 W. Gordon Pike Ave | |
| no | City | string(50) | Bloomington | |
| no | State | string(50) | IN | 2022 spec said string(2) |
| no | Zip | string(50) | 47403 | US and Canadian codes accepted; use `99999` for international. The 2022 spec said string(5) |
| no | International | string(500) | Itaim Bibi, São Paulo 01448-000 | International city, state and postal code in one string |
| no | Country | string(50) | BR | ISO two-letter country code |
| no | WorkStreetAddress | string(500) | 315 W. Gordon Pike #84 | |
| no | WorkCity | string(50) | Bloomington | |
| no | WorkState | string(2) | IN | |
| no | WorkZip | string(5) | 47403 | |
| no | Comments | string(1000) | Please send a brochure. | |
| no | PurchaseTimeframe | constant | Immediately; Less Than 3 Months; 3 to 6 Months; 6 to 12 Months; 1 to 2 Years; More Than 2 Years | Customer defines values |
| no | PurchaseType | constant | Primary, Secondary, Investment, Other, Broker | Must match one; Broker distinguishes brokers |
| no | Greeting | string(50) | Mr. | |
| no | MaritalStatus | constant | Single, Couple, Married, Divorced, Widowed | Must match one (2022 spec: Widow, no Couple) |
| no | IncomeLevel | constant | e.g. Less Than $300k; $300k to $500k | Customer defines values |
| no | PriceRange | constant | e.g. < $550K; $550K-$800K | Customer defines values |
| no | DesiredBedrooms | constant | Studio, 1 Bedroom, 2 Bedroom, 3 Bedroom | Customer defines values |
| no | Custom1 – Custom26 | alphanumeric | Custom Data | 26 fields; customer defines values |
| no | SalesID | integer | 1234 | Hard-assigns the prospect to a salesperson, overriding the lead lottery; the ID comes from CMS |
| no | AdminEmail | string | you@domain.com | Semicolon-delimited emails; sends a summary of data accepted, with success or failure |
| no | AlwaysSendAdminEmail | constant | True / False | If False, the email is only sent on failure |
| no | MultiChoice1 – MultiChoice6 | string | `;Condo;Single family;` | Semicolon-delimited, must begin and end with `;`; values must match the CMS multiple-choice questions exactly |
| no | IPAddress | string | 192.168.10.15 | The registrant's IP address |
| no | CMSCookieID | integer | 1541540 | Links website activity to the CMS customer record |
| no | FirstVisitCode | integer | 1 = 1st on-site visit, 2 = Internet inquiry, 3 = Phone, 4 = Event, 5 = Other | 1–5; defaults to 2 |
| no | Referrer | string | www.referrersite.com/page.html | Referring site or pay-per-click source ID |
| no | utm_source, utm_medium, utm_campaign, utm_content, utm_term | string | | Stored on the customer record. The 2022 spec described passing UTMs inside an encoded Referrer string; the updated spec lists them as separate fields |

`Active` is also accepted (`True`/`False`); it is not in either document. The plugin sends `Active = False` for inactive contacts.

## 5. Changes in the Updated Spec (vs. the 2022 document)

* The GET/query-string method, PHP example, archiving and validation guidance are gone; JSON is the only method described.
* Test Community ID is now 1213 (previously 215).
* Body type is stated as RAW / Plain Text.
* Added a CMSBrokerImport endpoint.
* Added a note to email support@buildercms.com on no response or an error, and references to the Gravity Forms and Contact Form 7 plugins from adv.design.
* Fields: State and Zip are now string(50); MaritalStatus adds Couple and uses Widowed; BestContact adds WeChat; Custom1–Custom26 (was Custom1–Custom4); `utm_*` are separate fields; AutoFollowupPlan and SalesID are listed; IncomeLevel and PriceRange example values changed.

## 6. Observed Behaviour (found while testing; not in BuilderCMS's documents)

**Reply format (POST).** The body is a JSON array, not the documented bare string, and may start with an invisible UTF-8 byte-order mark that must be removed before decoding:

```json
[{"Success":"True","Message":"Customer Imported Successfully"}]
```

| Situation | HTTP | `Success` | `Message` |
| --- | --- | --- | --- |
| Imported | 200 | True | Customer Imported Successfully |
| Same contact within 2 hours | 400 | False | Dupe within 2 Hour |
| Duplicate entry | 417 | True | Duplicate entries not allowed. |
| Missing first name | 400 | False | First name missing, followed by the start of a .NET stack trace |
| Wrong Community ID | 417 | False | Please provide valid credentials. Contact 561-214-4780 or support@buildercms.com if there are any questions. |
| Wrong content type | (not recorded) | (HTML page, no JSON) | A WCF "Request Error" page: unrecognized http body format value 'Json' |

The HTTP status number is not a reliable signal: 417 appears for both a `Success: True` and a `Success: False` reply.

**Order of checks.** In testing, a duplicate is detected first, then the Community ID, then the required fields. A wrong username or password was *not* rejected before the "First name missing" check, so sending a prospect without names validates the Community ID but not the username or password. CMS support confirmed there is no endpoint for validating credentials.

**Legacy (GET).** The reply is an HTML page containing `ImportSuccessful` on success. Both test Community IDs (215 and 1213) work.

**Service metadata.** `CmsService.svc?wsdl`, `?singleWsdl` and the service root return HTTP 500 (the WSDL export fails on a `SurveyInsert` operation); `/help` returns 404. There is no machine-readable list of operations.

**What the plugin does with this** (see `readme.md`): the POST body is an array sent as `text/plain`; replies are read from `Success`/`Message` (or "Successfully Imported"); legacy replies are checked for `ImportSuccessful`; a structured `Success: False` reply marks the entry Failed and stops Fluent Forms' automatic retries; the last import result is shown on the settings page.
