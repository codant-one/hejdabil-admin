import axios from '@axios'

class Contacts {

    get(params) {
        return axios.get('contacts', {params})
    }

    show(id) {
        return axios.get(`/contacts/${id}`)
    }

    getFiles(id, params) {
        return axios.get(`archived-contacts/${id}/files`, {params})
    }

    downloadZip(data) {
        return axios.post('/archived-contacts/downloadZip', data, {
            responseType: 'blob'
        })
    }
}

const contacts = new Contacts();

export default contacts;