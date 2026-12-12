---
paths:
  - 'app/Actions/Identity/**'
---

# Identity

## Renters are approved once, as a whole, and need a selfie on file
ReviewIdentityDocument::approveRenter approves all of a renter's pending documents together. It needs 2 different government IDs plus a Selfie on file. Rejection is still per document, so the renter replaces just that one. Selfie is not in DocumentType::governmentIds(): hasVerifiedIdentity() counts only government IDs, so renters approved before selfies existed stay verified. Renting also needs a complete profile (User::isReadyToRent()).
