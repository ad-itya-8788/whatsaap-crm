import { createRoot } from 'react-dom/client'
import EnquiryForm from '../../api_setup/frontend_api/EnquiryForm.jsx'

const root = document.getElementById('admin-enquiry-form')
const requestOptions = {
  credentials: 'same-origin',
  headers: {
    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
    'X-Enquiry-Form': root.dataset.proof,
  },
}

createRoot(root).render(
  <EnquiryForm publicForm logo={root.dataset.logo} apiBaseUrl={root.dataset.endpoint}
    typesEndpoint="/types" submitEndpoint="/submit" requestOptions={requestOptions} />,
)
