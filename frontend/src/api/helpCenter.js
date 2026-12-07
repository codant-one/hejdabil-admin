import axios from '@axios'

class HelpCenter {

  get(params) {
    return axios.get('/help-center', { params })
  }

  categories() {
    return axios.get('/help-center/categories')
  }

  category(label, params) {
    return axios.get(`/help-center/category/${encodeURIComponent(label)}`, { params })
  }

  video(slug) {
    return axios.get(`/help-center/video/${encodeURIComponent(slug)}`)
  }

  availability() {
    return axios.get('/help-center/availability')
  }

}

const helpCenter = new HelpCenter()

export default helpCenter
