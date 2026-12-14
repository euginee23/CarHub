---
paths:
  - 'app/Actions/Companies/**'
---

# Companies

## Rental companies are verified once, then trusted to list
A rental company applies through SubmitCompanyApplication with company_name, business_address, a Mayor's / Business permit (DocumentType::BusinessPermit) and a representative's government ID. No OR/CR is collected. ReviewCompanyApplication::approve sets company_verified_at and copies company_name/company_address onto the user. After that, vehicles go live when the company publishes them: there is deliberately no per-vehicle admin approval, only ModerateVehicle take-downs after the fact.

## Company applications also need the representative's selfie holding the ID
Besides the business permit and the representative's government ID, SubmitCompanyApplication now gets a DocumentType::Selfie (camera via x-identity.camera, JPG/PNG only), so the admin can compare the face with the ID, the same way renters are checked. Face matching is done by the admin, not by a service: CarHub uses no external KYC/face API.

## Company contracts are retired, never deleted
Rental companies can upload their own contract (PDF/JPG/PNG on the private local disk, company_contracts table). Replacing or removing it sets retired_at; the file stays, because signed RentalContract snapshots point at it by id (snapshot.company_contract) and renters must still be able to open what they agreed to. At checkout SignRentalContract refuses unless the renter ticked agreement to the exact current company contract id. CompanyContractPolicy: admin, the company, or a renter with any booking with that company.
