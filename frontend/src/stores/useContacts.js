import { defineStore } from 'pinia'
import Contacts from '@/api/contacts'

export const useContactsStores = defineStore('contacts', {
    state: () => ({
        contacts: {},
        loading: false,
        last_page: 1,
        contactsTotalCount: 6,
        files: {},
        filesLastPage: 1,
        filesTotalCount: 0
    }),
    getters:{
        getContacts(){
            return this.contacts
        },
        getFiles(){
            return this.files
        }
    },
    actions: {
        setLoading(payload){
            this.loading = payload
        },
        fetchContacts(params) {
            this.setLoading(true)
            
            return Contacts.get(params)
                .then((response) => {
                    this.contacts = response.data.data.contacts.data
                    this.last_page = response.data.data.contacts.last_page
                    this.contactsTotalCount = response.data.data.contactsTotalCount
                })
                .catch(error => console.log(error))
                .finally(() => {
                    this.setLoading(false)
                })
            
        },
        fetchContactFiles(params) {
            this.setLoading(true)
            
            return Contacts.getFiles(params.id, params)
                .then((response) => {
                    this.files = response.data.data.files.data
                    this.filesLastPage = response.data.data.files.last_page
                    this.filesTotalCount = response.data.data.filesTotalCount
                })
                .catch(error => console.log(error))
                .finally(() => {
                    this.setLoading(false)
                })
            
        },
        showContact(id) {
            this.setLoading(true)

            return Contacts.show(id)
                .then((response) => {
                    if(response.data.success)
                        return Promise.resolve(response.data.data.contact)
                })
                .catch(error => Promise.reject(error))
                .finally(() => {
                    this.setLoading(false)
                })
            
        },
    }
})
