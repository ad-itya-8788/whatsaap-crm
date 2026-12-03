const API_URL = "https://whatsaap-crm.onrender.com/api/v1/enquiries";

const API_KEY = "wacrm_live_7b795fd08ca9a56c831a15f30c91a3ecf7527d3e846ce630bd24beac914caeee";

async function sendWhatsAppMessage() {
    try {
        if (!API_KEY) {
            throw new Error("API key is missing");
        }

        const payload = {
            enquiry_id: `ENQ${Date.now()}`,
            enquiry_type: "hello",
            phone: "917066201454",
            name: "Aditya chavhan naya Dusra Number"
        };

        const response = await fetch(API_URL, {
            method: "POST",
            headers: {
                Authorization: `Bearer ${API_KEY}`,
                Accept: "application/json",
                "Content-Type": "application/json"
            },
            body: JSON.stringify(payload)
        });

        const result = await response.json();

        if (!response.ok) {
            throw new Error(
                result.error?.message ||
                result.message ||
                "Enquiry request failed"
            );
        }

        console.log(`Enquiry ${result.data.enquiry_id} was accepted by the CRM.`);
        console.log(`Current WhatsApp status: ${result.data.status}`);
        console.log(`CRM conversation ID: ${result.data.conversation_id}`);
        if (!["delivered", "read"].includes(result.data.status)) {
            console.log("This is not a delivery confirmation. Check API Logs in the CRM for the final delivered or failed status.");
        }

        return result;

    } catch (error) {
        console.error("Error:", error.message);
        process.exitCode = 1;
    }
}

// Automatically execute when the file runs
sendWhatsAppMessage();