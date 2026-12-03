import { createRoot } from 'react-dom/client'
import EnquiryForm from '../../api_setup/frontend_api/EnquiryForm.jsx'

createRoot(document.getElementById('enquiry-test')).render(
  <EnquiryForm
    apiBaseUrl="/settings/enquiry-test"
    typesEndpoint="/types"
    submitEndpoint="/submit"
    requestOptions={{ headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } }}
  />,
)
