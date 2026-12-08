import axios from '@axios'

class Contacts {

    get(params) {
        return axios.get('contacts', {params})
    }

    show(id) {
        return axios.get(`/contacts/${id}`)
    }
    
}

const contacts = new Contacts();

export default contacts;