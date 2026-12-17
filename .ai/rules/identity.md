---
paths:
  - 'app/Actions/Identity/**'
---

# Identity

## Renters are approved once, as a whole, and need a selfie on file
ReviewIdentityDocument::approveRenter approves all of a renter's pending documents together. It needs 2 different government IDs plus a Selfie on file. Rejection is still per document, so the renter replaces just that one. Selfie is not in DocumentType::governmentIds(): hasVerifiedIdentity() counts only government IDs, so renters approved before selfies existed stay verified. Renting also needs a complete profile (User::isReadyToRent()).

## Card IDs need a front and a back photo; passports only the photo page
Since Dec 17, 2026 every government card ID (license, PhilSys, UMID, PRC, postal, voter's) is uploaded as front (`path`) plus back (`back_path`) on one VerificationDocument; `DocumentType::needsBackPhoto()` decides, and a passport (photo page) and the selfie have no back. SubmitIdentityDocument refuses a card ID without a back and ignores a back for other types. IDs approved before this have no back and stay valid: don't force re-uploads; admin review shows "No back photo" for them. The back is served by `documents.back` under the same `view` policy as the front, and withdrawing deletes both files.
